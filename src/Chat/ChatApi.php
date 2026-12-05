<?php

namespace AskRex\Chat;

use AskRex\Browser\BrowserRunner;
use AskRex\Browser\BrowserToolSet;
use AskRex\Code\CodeChecks;
use AskRex\Code\CodeMirror;
use AskRex\Code\CodeToolSet;
use AskRex\Engine\AgentLoop;
use AskRex\Engine\AssistantException;
use AskRex\Engine\AttachmentStore;
use AskRex\Engine\ConversationStore;
use AskRex\Engine\FallbackClient;
use AskRex\Engine\ModelClient;
use AskRex\Engine\ModelRouter;
use AskRex\Engine\ModelUnavailableException;
use AskRex\Engine\Models;
use AskRex\Engine\Pricing;
use AskRex\Engine\StopSignal;
use AskRex\Engine\ToolSetInterface;
use AskRex\Knowledge\KnowledgeSearch;
use AskRex\Knowledge\KnowledgeSettings;
use AskRex\Knowledge\KnowledgeToolSet;
use AskRex\Mcp\DoorClient;
use AskRex\Mcp\DoorException;
use AskRex\Mcp\DoorToolSet;
use AskRex\Prompt\BackofficePrompt;
use AskRex\Registry\ServerRegistry;
use AskRex\Support\Config;
use AskRex\Support\Log;

/**
 * The brain's API for REX servers (phase 1). Every request is a signed POST from a registered REX server
 * (X-AskRex-Server / -Timestamp / -Signature, docs/contracts/server-registry.md) with a JSON body that names the user;
 * questions also carry the user token, which is only forwarded to that server's door.
 *
 * Routes: /v1/chat, /v1/chat/stop, /v1/conversations, /v1/conversation, /v1/conversation/rename,
 * /v1/conversation/delete, /v1/conversation/restore, /v1/attachment/upload, /v1/attachment, /v1/chat/result (also
 * /v1/app/result), /v1/browser/frame (the live view of the test browser).
 * Attachments are stored here (ai_attachments, per server and user); REX forwards uploads and downloads.
 */
class ChatApi
{
    private const WINDOW = 60;
    private const MAX_QUESTION = 4000;

    private Config $config;
    private ServerRegistry $registry;

    public function __construct(Config $config, ServerRegistry $registry)
    {
        $this->config = $config;
        $this->registry = $registry;
    }

    /**
     * Handles one request.
     *
     * @param array<string, string> $headers lower-case header name => value
     * @return array{0: int, 1: array<string, mixed>} HTTP status and JSON body
     */
    public function handle(string $method, string $path, string $body, array $headers): array
    {
        if ($method !== 'POST') {
            return [405, ['error' => 'Use POST.']];
        }
        $server = $this->authenticate($body, $headers);
        if ($server === null) {
            return [401, ['error' => 'Not authorised.']];
        }
        $data = json_decode($body, true);
        $userId = (int) ($data['user_id'] ?? 0);
        if (!is_array($data) || $userId <= 0) {
            return [400, ['error' => 'Invalid request.']];
        }
        $store = new ConversationStore((string) $server['id'], new Pricing($this->config));
        $source = ($data['ctx'] ?? 'backoffice') === 'app' ? 'app' : 'backoffice';
        switch ($path) {
            case '/v1/chat':
                return $this->chat($server, $store, $userId, $source, $data, (string) ($headers['authorization'] ?? ''));
            case '/v1/app/result':
            case '/v1/chat/result':
                return $this->appResult($store, new AppRequests((string) $server['id']), $userId, (string) ($data['request_id'] ?? ''));
            case '/v1/action/result':
                return $this->actionResult($store, $userId, $source, $data);
            case '/v1/attachment/upload':
                return $this->upload((string) $server['id'], $userId, $data);
            case '/v1/attachment':
                $file = (new AttachmentStore((string) $server['id'], $this->config))->find((int) ($data['attachment_id'] ?? 0), $userId);
                if ($file === null) {
                    return [404, ['error' => 'File not found.']];
                }
                return [200, ['name' => $file['name'], 'kind' => $file['kind'], 'mime' => $file['mime'],
                    'text' => $file['kind'] === 'text' ? (string) $file['text'] : null,
                    'data' => $file['kind'] === 'text' ? null : base64_encode((string) $file['content'])]];
            case '/v1/browser/frame':
                return $this->browserFrame((string) $server['id'], $userId, $data);
            case '/v1/chat/stop':
                StopSignal::request((string) $server['id'], $userId, (string) ($data['request_id'] ?? ''));
                return [200, ['stopped' => true]];
            case '/v1/conversations':
                return [200, ['conversations' => $store->listForUser($userId, 50, $source)]];
            case '/v1/conversation':
                $id = (int) ($data['conversation_id'] ?? 0);
                return $store->belongsTo($id, $userId) ? [200, ['messages' => $store->displayMessages($id)]] : [404, ['error' => 'Conversation not found.']];
            case '/v1/conversation/rename':
                return $store->rename((int) ($data['conversation_id'] ?? 0), $userId, trim((string) ($data['title'] ?? '')))
                    ? [200, ['ok' => true]] : [404, ['error' => 'Conversation not found.']];
            case '/v1/conversation/delete':
            case '/v1/conversation/restore':
                return $store->setDeleted((int) ($data['conversation_id'] ?? 0), $userId, $path === '/v1/conversation/delete')
                    ? [200, ['ok' => true]] : [404, ['error' => 'Conversation not found.']];
        }
        return [404, ['error' => 'Unknown route.']];
    }

    /**
     * One question, answered once per request id (field app and backoffice): asking again with the same id (after a lost
     * connection) gives the stored outcome, and the answer is finished and stored even when the caller disconnects or
     * stops waiting (REX's wait is shorter than a slow model; it then asks /v1/chat/result).
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function chat(array $server, ConversationStore $store, int $userId, string $source, array $data, string $authorization): array
    {
        $requestId = (string) ($data['request_id'] ?? '');
        if (!StopSignal::validId($requestId)) {
            return $this->answer($server, $store, $userId, $source, $data, $authorization);
        }
        $requests = new AppRequests((string) $server['id']);
        if (!$requests->start($userId, $requestId)) {
            return $this->appResult($store, $requests, $userId, $requestId);
        }
        ignore_user_abort(true);
        [$status, $body] = $this->answer($server, $store, $userId, $source, $data, $authorization);
        if ($status === 200) {
            $requests->finish($userId, $requestId, (int) $body['conversation_id'], (int) ($body['message']['id'] ?? 0));
        } else {
            $conversationId = isset($body['conversation_id']) ? (int) $body['conversation_id'] : null;
            $requests->fail($userId, $requestId, $conversationId, (string) ($body['error'] ?? 'failed'));
        }
        return [$status, $body + ['request_id' => $requestId, 'status' => $status === 200 ? 'done' : 'failed']];
    }

    /**
     * The outcome of an action the user confirmed or cancelled in REX (REX ran it in the user's own session): added to
     * the conversation, so the model knows the created ids in the next question and the panel shows it after a reload.
     * Accepted only for a conversation of this user that shows the card of this action, so an action of a conversation
     * still stored in REX (from before the switch) can never land in a brain conversation with the same id.
     *
     * @param array<string, mixed> $data conversation_id, action_id, action, text, links, tables
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function actionResult(ConversationStore $store, int $userId, string $source, array $data): array
    {
        $conversationId = (int) ($data['conversation_id'] ?? 0);
        $actionId = (int) ($data['action_id'] ?? 0);
        $action = (string) ($data['action'] ?? '');
        $text = (string) ($data['text'] ?? '');
        if ($actionId <= 0 || $text === '' || !preg_match('/^[a-z0-9_:.-]{1,100}$/i', $action)) {
            return [400, ['error' => 'Invalid request.']];
        }
        if (!$store->belongsTo($conversationId, $userId, $source) || !self::showsCard($store->displayMessages($conversationId), $actionId)) {
            return [404, ['error' => 'Conversation not found.']];
        }
        $tables = array_values(array_filter((array) ($data['tables'] ?? []), 'is_array'));
        $links = array_values(array_filter((array) ($data['links'] ?? []), 'is_array'));
        $display = ['role' => 'assistant', 'text' => $text, 'links' => $links, 'tables' => $tables];
        $note = "[Action #$actionId ($action) result]\n" . $text;
        foreach ($tables as $table) {
            $note .= "\n" . ($table['title'] ?? 'Table') . ': ' . json_encode(['columns' => $table['columns'] ?? [], 'rows' => $table['rows'] ?? []]);
        }
        $messageId = $store->append($conversationId, $userId, 'user', [['type' => 'text', 'text' => $note]], $display);
        return [200, ['message' => ['id' => $messageId] + $display]];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    private static function showsCard(array $messages, int $actionId): bool
    {
        foreach ($messages as $message) {
            foreach ((array) ($message['actions'] ?? []) as $card) {
                if ((int) ($card['id'] ?? 0) === $actionId) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The stored outcome of a field app question: status running, done (with the answer) or failed (with the error).
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function appResult(ConversationStore $store, AppRequests $requests, int $userId, string $requestId): array
    {
        $request = $requests->find($userId, $requestId);
        if ($request === null) {
            return [404, ['error' => 'Unknown request.']];
        }
        $response = ['request_id' => $requestId, 'status' => $request->status,
            'conversation_id' => $request->conversation_id !== null ? (int) $request->conversation_id : null];
        if ($request->status === 'done') {
            $response['message'] = ['id' => (int) $request->message_id, 'role' => 'assistant']
                + (array) $store->findDisplay((int) $request->message_id, $userId);
        } elseif ($request->status === 'failed') {
            $response['error'] = (string) $request->error;
        }
        return [200, $response];
    }

    /**
     * Answers one question: the door's instructions and tools for this user, then the agent loop.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function answer(array $server, ConversationStore $store, int $userId, string $source, array $data, string $authorization): array
    {
        $question = trim((string) ($data['message'] ?? ''));
        if ($question === '' || mb_strlen($question) > self::MAX_QUESTION) {
            return [400, ['error' => 'Please enter a question (max ' . self::MAX_QUESTION . ' characters).']];
        }
        $token = stripos($authorization, 'Bearer ') === 0 ? substr($authorization, 7) : '';
        $requestId = (string) ($data['request_id'] ?? '');
        $conversationId = (int) ($data['conversation_id'] ?? 0);
        try {
            $this->checkLimits($store, $userId, $server);
            if ($conversationId > 0 && !$store->belongsTo($conversationId, $userId, $source)) {
                return [404, ['error' => 'Conversation not found.']];
            }
            // The providers for this task that are configured and that this client allows; the first answers.
            $allowed = !empty($server['allowed_providers']) ? (array) $server['allowed_providers'] : null;
            $task = ModelRouter::task($source, (string) ($data['mode'] ?? ''));
            $providers = (new ModelRouter($this->config))->candidates($task, $allowed);
            if (empty($providers)) {
                throw new AssistantException('No AI model is configured or allowed for this server on the Ask REX service.', 503);
            }
            $current = $conversationId > 0 ? (string) $store->provider($conversationId) : '';
            if ($current !== '' && in_array($current, $providers, true)) {
                // A stored conversation is continued by the provider that wrote it; no fallback.
                $providers = [$current];
            } else {
                $conversationId = $store->create($userId, $question, ['mode' => (string) ($data['mode'] ?? 'assistant')], $providers[0], $source);
            }
            // Files attached to this question (only the user's own, not used in another conversation).
            $attachments = new AttachmentStore((string) $server['id'], $this->config);
            $files = $attachments->forQuestion($userId, (array) ($data['attachment_ids'] ?? []), $conversationId);
            $attachments->attach(array_map('intval', array_column($files, 'id')), $conversationId);
            $doorUrl = $source === 'app' ? (string) $server['app_door_url'] : (string) $server['backoffice_door_url'];
            $door = new DoorClient($doorUrl, (string) $server['id'], (string) $server['secret'], $token, $requestId ?: bin2hex(random_bytes(8)), $conversationId);
            // With "Test in browser" the door adds REX's browser-testing instructions (when this user may use it).
            $rex = (array) ($door->initialize(!empty($data['browser']))['rex'] ?? []);
            $capabilities = (array) ($rex['capabilities'] ?? []);
            $browser = !empty($data['browser']) && ($capabilities['browser_tests'] ?? false) === true && $this->config->get('browser.enabled') === true;
            // The brain writes the backoffice prompt from the door's facts; older doors and the app door send their own.
            $system = $source !== 'app' && is_array($rex['facts'] ?? null)
                ? BackofficePrompt::blocks($rex['facts'], $browser)
                : (array) ($rex['systemBlocks'] ?? []);
            $turns = (int) ($this->config->get('ai.max_tool_turns') ?: 8);
            // Seconds after which no more tools are offered, so the answer comes in time.
            $budget = (int) ($this->config->get('ai.time_budget') ?: 150);
            if (in_array($data['mode'] ?? '', ['developer', 'diagnose'], true)) {
                // A code review or a diagnosis needs many steps (ticket, changes, diffs per file, logs, searches).
                [$turns, $budget] = [max(25, $turns), max(240, $budget)];
            }
            if ($browser) {
                // Testing in a browser: a step is often several actions and a screenshot.
                [$turns, $budget] = [max(60, $turns), max(420, $budget)];
            }
            $tools = $this->withKnowledge(new DoorToolSet($door, ($server['environment'] ?? 'production') === 'production'));
            $tools = $this->withCode($tools, ($capabilities['code_review'] ?? false) === true);
            if ($browser) {
                $tools = new BrowserToolSet(
                    $tools,
                    $door,
                    $this->runner(),
                    $attachments,
                    (string) $server['id'],
                    $userId,
                    (array) ($this->config->get('browser.allowed_origins') ?: []),
                    true
                );
                $tools->begin((int) ($data['conversation_id'] ?? 0) <= 0);
            }
            $tools = new BrainToolSet($tools, $attachments, $userId);
            // REX's instructions describe every tool REX has; the door offers this user only some of them.
            $system[] = ['type' => 'text', 'text' => 'Tools in this chat: ' . implode(', ', array_column($tools->definitions(), 'name'))
                . '. The instructions above may mention other tools (for example AI visit verification, test data or other'
                . ' proposals): a tool that is not in this list is not available in this chat, so never call it; if the user'
                . ' needs one, say it is not available here yet.'];
            $loop = new AgentLoop(
                new RequestScope($userId),
                $this->client($providers, $store, $conversationId),
                $tools,
                $store,
                $system,
                $turns,
                $budget
            );
            if ($browser) {
                $loop->nudgeWhen([self::class, 'browserNudge']);
            }
            if (StopSignal::validId($requestId)) {
                $serverId = (string) $server['id'];
                $loop->stopWhen(function () use ($serverId, $userId, $requestId) {
                    return StopSignal::requested($serverId, $userId, $requestId);
                });
            }
            try {
                $answer = $loop->run($conversationId, $question, (string) ($data['context'] ?? ''), $files);
            } finally {
                if (StopSignal::validId($requestId)) {
                    StopSignal::clear((string) $server['id'], $userId, $requestId);
                }
                if ($browser) {
                    // The next question's live view starts empty, even before that question clears it.
                    BrowserToolSet::clearFeed((string) $server['id'], $userId);
                }
            }
            return [200, ['conversation_id' => $conversationId, 'message' => $answer]];
        } catch (AssistantException | ModelUnavailableException $e) {
            return [$e->getCode() === 429 ? 429 : 502, ['error' => $e->getMessage(), 'conversation_id' => $conversationId ?: null]];
        } catch (DoorException $e) {
            Log::write('ask-rex-errors.txt', '[' . gmdate('Y-m-d H:i:s') . "] door {$server['id']}: " . $e->getMessage());
            return [502, ['error' => 'Ask REX could not reach this REX server\'s data right now. Please try again later.']];
        }
    }

    /**
     * The model client: the one provider, or the fallback chain when there are more.
     *
     * @param string[] $providers
     */
    private function client(array $providers, ConversationStore $store, int $conversationId): ModelClient
    {
        if (count($providers) === 1) {
            return Models::client($this->config, $providers[0]);
        }
        $config = $this->config;
        return new FallbackClient($providers, function (string $provider) use ($config): ModelClient {
            return Models::client($config, $provider);
        }, function (string $provider) use ($store, $conversationId): void {
            $store->setProvider($conversationId, $provider);
        });
    }

    /**
     * Stores a file REX forwarded ({name, data: base64}); returns the attachment for the chat (id, name, kind, size).
     *
     * @param array<string, mixed> $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function upload(string $serverId, int $userId, array $data): array
    {
        $bytes = base64_decode((string) ($data['data'] ?? ''), true);
        $maxBytes = (int) (($this->config->get('ai.attachments.max_mb') ?: 10) * 1024 * 1024);
        if ($bytes === false || $bytes === '') {
            return [400, ['error' => 'The file could not be uploaded.']];
        }
        if (strlen($bytes) > $maxBytes) {
            return [400, ['error' => 'Files can be at most ' . round($maxBytes / 1048576) . ' MB.']];
        }
        try {
            $store = new AttachmentStore($serverId, $this->config);
            return [200, ['attachment' => $store->storeBytes($userId, (string) ($data['name'] ?? 'file'), $bytes)]];
        } catch (\InvalidArgumentException $e) {
            return [400, ['error' => $e->getMessage()]];
        }
    }

    /**
     * The same limits as in REX: questions per hour and tokens per day per user, and the client's monthly budget.
     *
     * @param array<string, mixed> $server
     */
    private function checkLimits(ConversationStore $store, int $userId, array $server): void
    {
        $perHour = (int) ($this->config->get('ai.max_messages_per_hour') ?: 30);
        if ($store->questionsLastHour($userId) >= $perHour) {
            throw new AssistantException("You have reached the limit of $perHour questions per hour. Please try again later.", 429);
        }
        $perDay = (int) ($this->config->get('ai.max_tokens_per_day') ?: 2000000);
        if ($store->tokensToday($userId) >= $perDay) {
            throw new AssistantException('You have reached the daily usage limit of the assistant. Please try again tomorrow.', 429);
        }
        $budget = $server['monthly_budget_usd'] ?? null;
        if ($budget !== null && $store->costThisMonth() >= (float) $budget) {
            throw new AssistantException('Ask REX has used this month\'s budget for this server. It is available again on the 1st.', 429);
        }
    }

    /**
     * The registered, active server that signed the request, or null.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>|null
     */
    private function authenticate(string $body, array $headers): ?array
    {
        $serverId = (string) ($headers['x-askrex-server'] ?? '');
        $timestamp = (string) ($headers['x-askrex-timestamp'] ?? '');
        $signature = (string) ($headers['x-askrex-signature'] ?? '');
        if ($serverId === '' || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::WINDOW) {
            return null;
        }
        $server = $this->registry->active($serverId);
        if ($server === null) {
            return null;
        }
        $expected = hash_hmac('sha256', $timestamp . "\n" . $body, (string) $server['secret']);
        return hash_equals($expected, $signature) ? $server : null;
    }

    /**
     * The code tools run on the brain's mirror of the repositories (code.repos), when the door allows code review for
     * this user (initialize: rex.capabilities.code_review). They replace the door's code tools of older doors.
     */
    private function withCode(ToolSetInterface $inner, bool $allowed): ToolSetInterface
    {
        if (empty($this->config->get('code.repos'))) {
            return $inner;
        }
        $mirror = new CodeMirror($this->config);
        return new CodeToolSet($inner, $mirror, new CodeChecks($mirror, $this->config), $allowed);
    }

    /**
     * "Test in browser" with a ticket's test plan: models tend to stop halfway and ask whether to go on. When the answer
     * ends before results were recorded, or after recording without the closing report (get_test_plan after the last
     * recorded result), the model is told to finish; not when it proposed test data or another change (a Confirm card:
     * then it rightly waits for the user).
     *
     * @param string[] $used the tools used in this answer so far, in order
     */
    public static function browserNudge(array $used): ?string
    {
        $plan = in_array('save_test_plan', $used, true) || in_array('get_test_plan', $used, true);
        $proposed = (bool) preg_grep('/^(propose_|start_qc_batch$|call_api$)/', $used);
        if (!$plan || $proposed) {
            return null;
        }
        $lastRecord = array_search('record_test_results', array_reverse($used, true), true);
        $lastReport = array_search('get_test_plan', array_reverse($used, true), true);
        if ($lastRecord !== false && $lastReport !== false && $lastReport > $lastRecord) {
            return null;
        }
        return 'Do not stop to ask: Test in browser is ON, so carry out every remaining step of the test plan yourself in '
            . 'the test browser now. After each step, take browser_screenshot when its result is on the screen and record it '
            . 'with record_test_results: status (pass, fail, or blocked with the reason), performed (what you did with the '
            . 'exact values), actual (what the screen showed) and the screenshot\'s attachment_id. Then close the browser '
            . 'with browser_close, call get_test_plan and answer with the test report table (Step | Test performed (values) '
            . '| Expected | Actual | Result | Screenshot) and the overall result.';
    }

    private function runner(): BrowserRunner
    {
        return new BrowserRunner((string) $this->config->get('browser.runner_url'), (string) $this->config->get('browser.runner_secret'));
    }

    /**
     * The live view of the user's test browser: the action lines after $since and the latest frame after $after.
     *
     * @param array<string, mixed> $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function browserFrame(string $serverId, int $userId, array $data): array
    {
        if ($this->config->get('browser.enabled') !== true) {
            return [404, ['error' => 'The test browser is not available.']];
        }
        $live = BrowserToolSet::live($this->runner(), $serverId, $userId, (int) ($data['after'] ?? 0), (int) ($data['since'] ?? 0));
        $frame = $live['frame'] === null ? null : ['no' => $live['frame']['no'], 'jpeg' => base64_encode($live['frame']['jpeg'])];
        return [200, ['feed' => $live['feed'], 'frame' => $frame]];
    }

    /** The knowledge tools run on the brain's shared knowledge base when it is switched on (knowledge.enabled). */
    private function withKnowledge(ToolSetInterface $door): ToolSetInterface
    {
        $settings = new KnowledgeSettings($this->config);
        return $settings->enabled() ? new KnowledgeToolSet($door, $settings, new KnowledgeSearch($settings, $settings->embeddings())) : $door;
    }
}
