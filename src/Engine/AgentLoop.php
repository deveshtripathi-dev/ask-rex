<?php

namespace AskRex\Engine;

/**
 * Runs one user question: sends the conversation to the AI model, executes the tools it asks for,
 * and repeats until the model gives its answer. The full exchange is stored; the final answer gets
 * the tables and links the tools produced, for the chat panel. Used by the backoffice and the field app,
 * each with its own scope, tools and system prompt.
 */
class AgentLoop
{
    private const MAX_TABLES = 10;
    private const MAX_PHOTOS = 24;
    private const STOPPED = 'Stopped. Ask again or ask something else to continue.';

    /** @var ScopeInterface */
    private $scope;
    /** @var ModelClient */
    private $client;
    /** @var ToolSetInterface */
    private $tools;
    /** @var ConversationStore */
    private $store;
    /** @var array<int, array<string, mixed>> the system prompt blocks */
    private $system;
    /** @var int */
    private $maxToolTurns;
    /** @var int Stop offering tools after this many seconds, so the request ends well within the PHP time limit. */
    private $timeBudget;
    /** @var callable|null returns true when the user pressed Stop */
    private $stopCheck = null;
    /** @var callable|null given the tools used so far, an instruction to go on instead of ending, or null */
    private $nudge = null;
    private const MAX_NUDGES = 2;

    /**
     * @param array<int, array<string, mixed>> $system the system prompt blocks (the app builds its own prompt)
     */
    public function __construct(
        ScopeInterface $scope,
        ModelClient $client,
        ToolSetInterface $tools,
        ConversationStore $store,
        array $system,
        int $maxToolTurns,
        int $timeBudget = 150
    ) {
        $this->scope = $scope;
        $this->client = $client;
        $this->tools = $tools;
        $this->store = $store;
        $this->system = $system;
        $this->maxToolTurns = $maxToolTurns;
        $this->timeBudget = $timeBudget;
    }

    /**
     * A check, called before each AI call and each tool, that returns true when the user pressed Stop (StopSignal).
     */
    public function stopWhen(callable $check): void
    {
        $this->stopCheck = $check;
    }

    /**
     * A check, called when the model ends its answer while tools are still allowed: given the names of the tools used
     * in this answer, it returns an instruction to carry on (the model's text of that turn is dropped), or null to end.
     * At most MAX_NUDGES times per answer. Used for browser tests, which models tend to stop halfway to ask.
     */
    public function nudgeWhen(callable $nudge): void
    {
        $this->nudge = $nudge;
    }

    private function stopRequested(): bool
    {
        return $this->stopCheck !== null && (bool) ($this->stopCheck)();
    }

    /**
     * @param string $contextLine Description of the page the user is on, or ''
     * @param array<int, array<string, mixed>> $attachments files sent with the question (AttachmentStore rows)
     * @return array The displayed answer: id, role, text, tables, links
     */
    public function run(int $conversationId, string $question, string $contextLine, array $attachments = []): array
    {
        $userId = $this->scope->userId();
        $history = $this->store->apiMessages($conversationId);
        $userContent = [['type' => 'text', 'text' => ($contextLine !== '' ? "[$contextLine]\n" : '') . $question]];
        // The model gets the files with this question; the stored conversation keeps a reference line per file, so
        // later questions don't send them again (and the database doesn't hold them twice).
        $stored = $userContent;
        foreach ($attachments as $file) {
            $stored[] = ['type' => 'text', 'text' => AttachmentStore::reference($file) . ' (shown to you with this question)'];
        }
        $questionDisplay = ['text' => $question] + (empty($attachments) ? [] : ['attachments' => AttachmentStore::display($attachments)]);
        $this->store->append($conversationId, $userId, 'user', $stored, $questionDisplay);
        $history[] = ['role' => 'user', 'content' => array_merge($userContent, AttachmentStore::modelBlocks($attachments))];

        $system = $this->system;
        $definitions = $this->tools->definitions();
        $outputs = [];
        $texts = [];
        $started = time();
        $stopped = false;
        $response = (object) ['content' => [], 'stop_reason' => 'end_turn'];
        $used = [];
        $nudges = 0;

        for ($turn = 0;; $turn++) {
            if ($this->stopRequested()) {
                $stopped = true;
                break;
            }
            $allowTools = $turn < $this->maxToolTurns && time() - $started < $this->timeBudget;
            $textsBefore = count($texts);
            $response = $this->client->createMessage($system, $definitions, $history, $allowTools);
            if (empty($texts) && self::isEmpty($response)) {
                // Gemini sometimes answers with no text and no tool call at all; asking again usually works.
                // (An empty last turn after text written in an earlier turn is a normal end.)
                $response = $this->client->createMessage($system, $definitions, $history, $allowTools);
            }
            $messageId = $this->store->append($conversationId, $userId, 'assistant', $response->content, null, $response->usage ?? null, $response->model ?? null);
            $history[] = ['role' => 'assistant', 'content' => $response->content];
            // Models can write part of the answer in the same turn as a tool call; keep it all.
            foreach ($response->content as $block) {
                if ($block->type === 'text' && trim($block->text) !== '') {
                    $texts[] = trim($block->text);
                }
            }

            if ($response->stop_reason !== 'tool_use') {
                $note = $this->nudge !== null && $allowTools && $nudges < self::MAX_NUDGES ? ($this->nudge)($used) : null;
                if ($note === null || $note === '') {
                    break;
                }
                // Not done yet: drop this turn's text ("shall I continue?") and tell the model to go on.
                $nudges++;
                array_splice($texts, $textsBefore);
                $nudgeContent = [['type' => 'text', 'text' => $note]];
                $this->store->append($conversationId, $userId, 'user', $nudgeContent, null);
                $history[] = ['role' => 'user', 'content' => $nudgeContent];
                continue;
            }
            $results = [];
            foreach ($response->content as $block) {
                if ($block->type !== 'tool_use') {
                    continue;
                }
                // Every tool call still gets a result, or the stored conversation could not be continued.
                if ($stopped || $this->stopRequested()) {
                    $stopped = true;
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $block->id, 'content' => 'Stopped by the user before this step ran.', 'is_error' => true];
                    continue;
                }
                $input = json_decode(json_encode($block->input), true) ?: [];
                $result = $this->tools->execute($block->name, $input);
                $used[] = $block->name;
                // The door stores a proposal in REX and returns only its card (output.action); the brain never stores
                // or runs one, and a raw proposal that reaches it anyway is dropped (no Confirm card without REX).
                unset($result['output']['proposal']);
                $results[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $block->id,
                    'content' => $result['content'],
                    'is_error' => $result['is_error'],
                ];
                if (!empty($result['output'])) {
                    $outputs[] = $result['output'];
                }
            }
            $this->store->append($conversationId, $userId, 'user', $results, null);
            $history[] = ['role' => 'user', 'content' => $results];
            if ($stopped) {
                break;
            }
        }

        if ($stopped) {
            // Ends the turn with an assistant message, so the conversation can be continued after a stop.
            $messageId = $this->store->append($conversationId, $userId, 'assistant', [['type' => 'text', 'text' => 'Stopped by the user.']], null);
            $texts[] = '_' . self::STOPPED . '_';
            $response = (object) ['content' => [], 'stop_reason' => 'end_turn'];
        }
        $display = $this->display($response, $texts, $outputs);
        $this->store->setDisplay($messageId, $display);
        return ['id' => $messageId, 'role' => 'assistant'] + $display;
    }

    private static function isEmpty(object $response): bool
    {
        foreach ($response->content as $block) {
            if ($block->type === 'tool_use' || ($block->type === 'text' && trim($block->text) !== '')) {
                return false;
            }
        }
        return $response->stop_reason !== 'tool_use';
    }

    /**
     * @param string[] $texts Text written by the model in all turns of this run, in order
     */
    private function display(object $response, array $texts, array $outputs): array
    {
        // Some models write a full answer, call a tool, then write it again: drop earlier text the final text restates.
        $final = (string) end($texts);
        $texts = array_filter($texts, function ($text) use ($final) {
            return $text === $final || strncmp($text, $final, 40) !== 0;
        });
        $text = implode("\n\n", $texts);
        if ($response->stop_reason === 'refusal') {
            $text = 'Sorry, I can\'t help with this request.';
        } elseif ($response->stop_reason === 'max_tokens') {
            $text .= "\n\n_(The answer was cut off because it was too long.)_";
        } elseif ($text === '' && empty($outputs)) {
            $text = 'The AI model returned an empty answer. Please ask again, or rephrase the question.';
        }

        $tables = [];
        $links = [];
        $actions = [];
        $photos = [];
        foreach ($outputs as $output) {
            // Photos a tool points at (e.g. verify_visit's evidence), shown as thumbnails: only https image URLs.
            foreach ($output['photos'] ?? [] as $photo) {
                if (count($photos) < self::MAX_PHOTOS && preg_match('#^https://[^\s"\'<>]+$#', (string) $photo['url'])) {
                    $photos[$photo['url']] = ['url' => $photo['url'], 'caption' => (string) ($photo['caption'] ?? '')];
                }
            }
            if (isset($output['link'])) {
                // One button per page, even when several tools link to it (e.g. check_project_setup and open_page).
                $links[$output['link']['url']] = $output['link'];
            }
            if (isset($output['action'])) {
                $actions[] = $output['action'];
            }
            if (isset($output['rows']) && !empty($output['rows'])) {
                $rows = array_map('array_values', $output['rows']);
                // Models sometimes fetch the same data twice (e.g. again to add a chart): show it once, with the chart.
                // The title counts too, so different requests with the same answer (e.g. two 404s) both stay.
                $key = md5(json_encode([$output['title'], $output['columns'], $rows]));
                if (isset($tables[$key])) {
                    $tables[$key]['chart'] = $output['chart'] ?? $tables[$key]['chart'];
                    continue;
                }
                if (count($tables) < self::MAX_TABLES) {
                    $tables[$key] = [
                        'title' => $output['title'],
                        'columns' => $output['columns'],
                        'rows' => $rows,
                        'truncated' => $output['truncated'],
                        'chart' => $output['chart'] ?? null,
                    ];
                }
            }
        }
        return [
            'text' => trim($text), 'tables' => array_values($tables), 'links' => array_values($links), 'actions' => $actions,
            'photos' => array_values($photos),
        ];
    }
}
