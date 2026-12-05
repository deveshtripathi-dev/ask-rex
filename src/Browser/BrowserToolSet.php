<?php

namespace AskRex\Browser;

use AskRex\Engine\AttachmentStore;
use AskRex\Engine\ToolSetInterface;
use AskRex\Mcp\DoorClient;
use AskRex\Mcp\DoorException;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The test browser (phase 5) in the brain's central browser runner instead of a runner on each REX server: browser_open,
 * browser_act, browser_screenshot and browser_close, as REX's own tools (Tester mode, "Test in browser" on).
 *
 * The door decides who may use it (initialize: rex.capabilities.browser_tests, only on test servers) and makes the
 * login: askrex/browserLogin returns a "remember me" cookie of the server's browser-test user (never a password),
 * askrex/browserLogout removes it when the browser closes. The brain only opens pages of origins in
 * browser.allowed_origins (the test-server allowlist), and the runner checks its own RUNNER_ALLOWED_ORIGINS too.
 * Screenshots are stored as the user's attachments in the brain, for record_test_results.
 */
class BrowserToolSet implements ToolSetInterface
{
    public const TOOLS = ['browser_open', 'browser_act', 'browser_screenshot', 'browser_close'];
    private const ACTIONS = ['click', 'type', 'select', 'press', 'navigate', 'scroll', 'wait', 'look'];
    private const FEED_LINES = 30;

    private ToolSetInterface $inner;
    private DoorClient $door;
    private BrowserRunner $runner;
    private AttachmentStore $attachments;
    private string $serverId;
    private int $userId;
    /** @var string[] */
    private array $allowedOrigins;
    private bool $allowed;
    /** @var array<int, array<string, mixed>>|null */
    private ?array $definitions = null;

    /**
     * @param string[] $allowedOrigins browser.allowed_origins: the test servers whose pages may be opened
     * @param bool $allowed the door allows the test browser for this user and the question asked for it
     */
    public function __construct(
        ToolSetInterface $inner,
        DoorClient $door,
        BrowserRunner $runner,
        AttachmentStore $attachments,
        string $serverId,
        int $userId,
        array $allowedOrigins,
        bool $allowed
    ) {
        $this->inner = $inner;
        $this->door = $door;
        $this->runner = $runner;
        $this->attachments = $attachments;
        $this->serverId = $serverId;
        $this->userId = $userId;
        $this->allowedOrigins = array_map(function ($origin) {
            return strtolower(rtrim((string) $origin, '/'));
        }, $allowedOrigins);
        $this->allowed = $allowed && !empty($this->allowedOrigins);
    }

    public function definitions(): array
    {
        if ($this->definitions === null) {
            $this->definitions = array_values(array_filter($this->inner->definitions(), function (array $tool) {
                return !in_array($tool['name'], self::TOOLS, true);
            }));
            if ($this->allowed) {
                $this->definitions = array_merge($this->definitions, self::own());
            }
        }
        return $this->definitions;
    }

    public function execute(string $name, array $input): array
    {
        if (!in_array($name, self::TOOLS, true)) {
            return $this->inner->execute($name, $input);
        }
        if (!$this->allowed) {
            return ['content' => "Tool $name is not available in this chat.", 'is_error' => true, 'output' => []];
        }
        try {
            switch ($name) {
                case 'browser_open':
                    $note = self::describe($this->open((string) ($input['path'] ?? '/') ?: '/', ($input['viewport'] ?? '') === 'phone' ? 'phone' : 'desktop'));
                    break;
                case 'browser_act':
                    $note = self::describe($this->act($input));
                    break;
                case 'browser_screenshot':
                    $note = $this->screenshot((string) ($input['name'] ?? ''));
                    break;
                default:
                    $this->close();
                    $note = 'The test browser is closed.';
            }
        } catch (\InvalidArgumentException $e) {
            return ['content' => $e->getMessage(), 'is_error' => true, 'output' => []];
        } catch (\RuntimeException | DoorException $e) {
            return ['content' => 'The test browser did not respond: ' . $e->getMessage(), 'is_error' => true, 'output' => []];
        }
        return ['content' => (string) json_encode(['note' => $note], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'is_error' => false,
            'output' => ['note' => $note]];
    }

    /**
     * The start of a browser question: an empty live feed, and in a new chat no browser of an earlier chat (the live
     * view would show its last page until the model opens a new one). In the same chat the open browser stays.
     */
    public function begin(bool $newChat): void
    {
        if ($newChat) {
            $this->close();
        }
        self::clearFeed($this->serverId, $this->userId);
    }

    /** An empty live feed (before and after each browser question, so the chat never shows another question's actions). */
    public static function clearFeed(string $serverId, int $userId): void
    {
        DB::table('ai_browser_sessions')->where('server_id', $serverId)->where('user_id', $userId)
            ->update(['feed' => '[]', 'feed_n' => 0, 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * The live view (GET /assistant/browser/frame in REX, through /v1/browser/frame): the actions after line $since and
     * the open browser's latest frame when newer than $after.
     *
     * @return array{feed: array{lines: string[], n: int}, frame: array{no: int, jpeg: string}|null}
     */
    public static function live(BrowserRunner $runner, string $serverId, int $userId, int $after, int $since): array
    {
        $row = DB::table('ai_browser_sessions')->where('server_id', $serverId)->where('user_id', $userId)->first();
        if ($row === null) {
            return ['feed' => ['lines' => [], 'n' => 0], 'frame' => null];
        }
        $lines = (array) json_decode((string) $row->feed, true);
        $new = max(0, (int) $row->feed_n - $since);
        // The runner numbers each browser's frames from 1; frame_base keeps the numbers the chat sees rising.
        $base = (int) $row->frame_base;
        $frame = $row->runner_session ? $runner->frame((string) $row->runner_session, max(0, $after - $base)) : null;
        return [
            'feed' => ['lines' => $new > 0 ? array_slice($lines, -min($new, count($lines))) : [], 'n' => (int) $row->feed_n],
            'frame' => $frame === null ? null : ['no' => $base + $frame['no'], 'jpeg' => $frame['jpeg']],
        ];
    }

    /**
     * Opens a new browser at a page of this server (replacing an open one), logged in as its browser-test user.
     *
     * @return array<string, mixed> the page
     */
    private function open(string $path, string $viewport): array
    {
        $this->close();
        $login = $this->door->request('askrex/browserLogin', []);
        $base = rtrim((string) ($login['base_url'] ?? ''), '/');
        $cookie = (array) ($login['cookie'] ?? []);
        if (!$this->originAllowed($base) || ($cookie['value'] ?? '') === '') {
            $this->logout((string) ($cookie['value'] ?? ''));
            throw new \InvalidArgumentException('The test browser may not open this server (' . ($base ?: 'no address')
                . '): it is not in the brain\'s list of test servers.');
        }
        $url = preg_match('#^https?://#i', $path) ? $path : $base . '/' . ltrim($path, '/');
        if (!$this->originAllowed($url)) {
            $this->logout((string) $cookie['value']);
            throw new \InvalidArgumentException('Only pages of this test server can be opened.');
        }
        try {
            $page = $this->runner->start($url, [['name' => (string) $cookie['name'], 'value' => (string) $cookie['value']]], $viewport);
        } catch (\Throwable $e) {
            $this->logout((string) $cookie['value']);
            throw $e;
        }
        // Above every frame number of an earlier browser (milliseconds, room for 1000 frames per millisecond between opens).
        $this->save(['runner_session' => (string) ($page['id'] ?? ''), 'login' => (string) $cookie['value'],
            'frame_base' => (int) floor(microtime(true) * 1000) * 1000]);
        $this->feed('Opened ' . ($page['url'] ?? $path));
        return $page;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> the page after the action
     */
    private function act(array $input): array
    {
        $action = (string) ($input['action'] ?? '');
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('action is one of ' . implode(', ', self::ACTIONS) . '.');
        }
        if ($action === 'navigate' && preg_match('#^https?://#i', (string) ($input['url'] ?? '')) && !$this->originAllowed((string) $input['url'])) {
            throw new \InvalidArgumentException('Only pages of this test server can be opened.');
        }
        $session = $this->session();
        $params = ['action' => $action] + array_intersect_key($input, array_flip(['ref', 'text', 'submit', 'key', 'url', 'direction', 'seconds']));
        $page = $action === 'look' ? $this->runner->snapshot($session) : $this->runner->act($session, $params);
        $this->feed(trim((string) ($input['label'] ?? '')) ?: ucfirst($action));
        return $page;
    }

    private function screenshot(string $name): string
    {
        $png = $this->runner->screenshot($this->session());
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', $name) ?: 'browser-test';
        $file = $this->attachments->storeBytes($this->userId, $name . '.png', $png);
        return "Screenshot saved: attachment_id {$file['id']}.";
    }

    /** Closes the browser and ends the browser-test user's login on the REX server. */
    private function close(): void
    {
        $row = DB::table('ai_browser_sessions')->where('server_id', $this->serverId)->where('user_id', $this->userId)->first();
        if ($row === null) {
            return;
        }
        if ($row->runner_session) {
            $this->runner->close((string) $row->runner_session);
        }
        $this->logout((string) $row->login);
        $this->save(['runner_session' => null, 'login' => null]);
    }

    private function logout(string $login): void
    {
        if ($login === '') {
            return;
        }
        try {
            $this->door->request('askrex/browserLogout', ['cookie' => $login]);
        } catch (DoorException $e) {
            // The login file stays until the next login of this user, which replaces it.
        }
    }

    private function session(): string
    {
        $session = DB::table('ai_browser_sessions')->where('server_id', $this->serverId)->where('user_id', $this->userId)->value('runner_session');
        if (!$session) {
            throw new \InvalidArgumentException('No browser is open. Call browser_open first.');
        }
        return (string) $session;
    }

    private function originAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $origin = strtolower($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        return in_array($origin, $this->allowedOrigins, true);
    }

    /** Adds an action line to the live feed (the page itself is streamed as video, see live()). */
    private function feed(string $label): void
    {
        $row = DB::table('ai_browser_sessions')->where('server_id', $this->serverId)->where('user_id', $this->userId)->first();
        $lines = $row ? (array) json_decode((string) $row->feed, true) : [];
        $lines = array_slice(array_merge($lines, [mb_substr($label, 0, 160)]), -self::FEED_LINES);
        $this->save(['feed' => (string) json_encode($lines, JSON_UNESCAPED_UNICODE), 'feed_n' => ($row ? (int) $row->feed_n : 0) + 1]);
    }

    /** @param array<string, mixed> $values */
    private function save(array $values): void
    {
        DB::table('ai_browser_sessions')->updateOrInsert(
            ['server_id' => $this->serverId, 'user_id' => $this->userId],
            $values + ['updated_at' => gmdate('Y-m-d H:i:s')]
        );
    }

    /**
     * A page from the runner as compact text for the model: url, dialogs and errors, the elements with their refs,
     * then the visible text.
     *
     * @param array<string, mixed> $page
     */
    private static function describe(array $page): string
    {
        $lines = ['URL: ' . ($page['url'] ?? ''), 'Title: ' . ($page['title'] ?? '')];
        foreach ((array) ($page['dialogs'] ?? []) as $message) {
            $lines[] = "Dialog (accepted): $message";
        }
        foreach ((array) ($page['errors'] ?? []) as $message) {
            $lines[] = "Error: $message";
        }
        $lines[] = 'Elements:';
        foreach ((array) ($page['elements'] ?? []) as $el) {
            $extra = [];
            foreach (['value', 'checked', 'disabled'] as $field) {
                if (isset($el[$field]) && $el[$field] !== '' && $el[$field] !== false) {
                    $extra[] = $field . '=' . (is_bool($el[$field]) ? 'yes' : $el[$field]);
                }
            }
            if (!empty($el['options'])) {
                $extra[] = 'options: ' . implode(' | ', (array) $el['options']);
            }
            $lines[] = "[{$el['ref']}] {$el['role']} \"{$el['name']}\"" . ($extra ? ' (' . implode('; ', $extra) . ')' : '');
        }
        $lines[] = 'Page text:';
        $lines[] = (string) ($page['text'] ?? '');
        return implode("\n", $lines);
    }

    /** @return array<int, array<string, mixed>> REX's descriptions and input of the browser tools */
    private static function own(): array
    {
        return [
            ['name' => 'browser_open', 'description' => 'Open a real browser, logged in as this server\'s browser-test user, at a page '
                . 'of this backoffice (e.g. "/" or "/planning"), to carry out test steps like a tester. Replaces a browser that is '
                . 'already open. Returns the page: elements as [ref] role "name" and the visible text. Then use browser_act.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'path' => ['type' => 'string', 'description' => 'Path on this server, default "/".'],
                    'viewport' => ['type' => 'string', 'enum' => ['desktop', 'phone'], 'description' => 'Default desktop.']]]],
            ['name' => 'browser_act', 'description' => 'One action in the open test browser, like a tester: click (ref), type (ref, '
                . 'text; submit true presses Enter), select (ref, text = the option), press (key, e.g. Enter/Escape), navigate (url: '
                . 'a path of this server), scroll (direction), wait (seconds 1-10, for slow pages), look (just show the page again). '
                . 'Refs come from the latest page. label: what you do, in a few words for the tester watching (e.g. "Click Accept '
                . 'invite"). Returns the page after it.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'action' => ['type' => 'string', 'enum' => self::ACTIONS], 'label' => ['type' => 'string'],
                    'ref' => ['type' => 'string', 'description' => 'Element ref, like e12.'], 'text' => ['type' => 'string'],
                    'submit' => ['type' => 'boolean'], 'key' => ['type' => 'string'], 'url' => ['type' => 'string'],
                    'direction' => ['type' => 'string', 'enum' => ['down', 'up']], 'seconds' => ['type' => 'integer']],
                    'required' => ['action', 'label']]],
            ['name' => 'browser_screenshot', 'description' => 'Save a screenshot of the open test browser as evidence. Returns an '
                . 'attachment_id to pass to record_test_results for the step it shows. Take it when the result of a step is on the screen.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Short file name, e.g. RD-391-step-3.']]]],
            ['name' => 'browser_close', 'description' => 'Close the test browser when the testing is done (it also closes by itself '
                . 'after 10 idle minutes).', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]],
        ];
    }
}
