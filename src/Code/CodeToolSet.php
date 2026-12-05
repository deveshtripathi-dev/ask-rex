<?php

namespace AskRex\Code;

use AskRex\Engine\ToolSetInterface;
use AskRex\Support\Log;

/**
 * The code tools (phase 5) on the brain's central mirror instead of a checkout on each REX server: find_code_changes,
 * get_code_diff, read_code, search_code, find_implementation and run_code_checks, with the names, descriptions and
 * input of REX's own tools (Helper\Assistant\Tools). The door still decides who may use them: they are offered only
 * when the door's initialize says code_review is on for this user (REX's QA mode with ai.code_review.enabled).
 * column_usage stays a door tool: it reads REX's setting columns.
 */
class CodeToolSet implements ToolSetInterface
{
    public const TOOLS = ['find_code_changes', 'get_code_diff', 'read_code', 'search_code', 'find_implementation', 'run_code_checks'];
    private const MAX_CHARS = 30000;
    private const MAX_LINES = 300;
    private const ROWS_FOR_MODEL = 100;
    private const MAX_KEYS = 8;
    private const MAX_ROWS = 120;
    private const LOCALES = 'locales/en.yml';
    /** Layer per path, first match wins (find_implementation). */
    private const LAYERS = [
        '#^routes/#' => 'route',
        '#(^|/)Controller/#' => 'controller',
        '#(^|/)Helper/#' => 'helper',
        '#(^|/)(Service|Model)/#' => 'service/model',
        '#(^|/)Plugin/#' => 'plugin',
        '#\.(html|twig)$#' => 'template',
        '#(^|/)(client|src/react|Resources/Js)/|\.(js|vue)$#' => 'javascript',
        '#(^|/)migrations/#' => 'migration',
        '#^locales/|\.ya?ml$#' => 'translation',
    ];

    private ToolSetInterface $inner;
    private CodeMirror $mirror;
    private CodeChecks $checks;
    private bool $allowed;
    /** @var array<int, array<string, mixed>>|null */
    private ?array $definitions = null;

    /** @param bool $allowed the door allows code review for this user (initialize: rex.capabilities.code_review) */
    public function __construct(ToolSetInterface $inner, CodeMirror $mirror, CodeChecks $checks, bool $allowed)
    {
        $this->inner = $inner;
        $this->mirror = $mirror;
        $this->checks = $checks;
        $this->allowed = $allowed && !empty($mirror->names());
    }

    public function definitions(): array
    {
        if ($this->definitions === null) {
            // A door that still offers its own code tools (before phase 5) is overruled: these run on the mirror.
            $this->definitions = array_values(array_filter($this->inner->definitions(), function (array $tool) {
                return !in_array($tool['name'], self::TOOLS, true);
            }));
            if ($this->allowed) {
                $this->definitions = array_merge($this->definitions, $this->own());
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
                case 'find_code_changes':
                    $output = $this->findCodeChanges($input);
                    break;
                case 'get_code_diff':
                    $output = $this->getCodeDiff($input);
                    break;
                case 'read_code':
                    $output = $this->readCode($input);
                    break;
                case 'search_code':
                    $output = $this->searchCode($input);
                    break;
                case 'find_implementation':
                    $output = $this->findImplementation($input);
                    break;
                default:
                    $output = $this->runCodeChecks($input);
            }
        } catch (\InvalidArgumentException $e) {
            return ['content' => $e->getMessage(), 'is_error' => true, 'output' => []];
        } catch (\Throwable $e) {
            // Every tool_use must get a tool_result, or the stored conversation can't be continued.
            Log::write('ask-rex-errors.txt', '[' . gmdate('Y-m-d H:i:s') . "] $name: " . $e->getMessage());
            return ['content' => 'The tool failed unexpectedly.', 'is_error' => true, 'output' => []];
        }
        return ['content' => self::forModel($output), 'is_error' => false, 'output' => $output];
    }

    /** @return array<int, array<string, mixed>> */
    private function own(): array
    {
        $repo = ['type' => 'string', 'enum' => $this->mirror->names(), 'description' => 'Repository.'];
        $ref = ['type' => 'string', 'description' => 'Branch or commit; default the base branch.'];
        return [
            ['name' => 'find_code_changes', 'description' => 'Find the code change for a ticket in all repositories ('
                . implode(', ', $this->mirror->names()) . '): branches named after the ticket (rbr/9610), whether they are merged '
                . 'into the base branch, their commits and changed files. Branches sometimes also contain commits of other '
                . 'tickets; those are marked.',
                'input_schema' => ['type' => 'object', 'properties' => ['ticket' => ['type' => 'string', 'description' => 'Ticket key, e.g. RBR-9610.']],
                    'required' => ['ticket']]],
            ['name' => 'get_code_diff', 'description' => 'Show the diff of a ticket branch (e.g. origin/rbr/9610, everything it adds '
                . 'to the base branch) or of a single commit hash, optionally limited to one file path. Prefer one file at a time for '
                . 'large changes.',
                'input_schema' => ['type' => 'object', 'properties' => ['repo' => $repo,
                    'ref' => ['type' => 'string', 'description' => 'Branch (origin/rbr/9610) or commit hash.'],
                    'path' => ['type' => 'string', 'description' => 'Optional file path within the repository.']], 'required' => ['repo', 'ref']]],
            ['name' => 'read_code', 'description' => 'Read lines of a file as they are on a branch or commit (default: the base '
                . 'branch), to see the context around a change or how a changed function is used. Max ' . self::MAX_LINES . ' lines per call.',
                'input_schema' => ['type' => 'object', 'properties' => ['repo' => $repo, 'path' => ['type' => 'string'], 'ref' => $ref,
                    'start_line' => ['type' => 'integer'], 'end_line' => ['type' => 'integer']], 'required' => ['repo', 'path']]],
            ['name' => 'search_code', 'description' => 'Search a repository for plain text (case-insensitive, not a regex), e.g. a '
                . 'changed function name, translation key, route or column, to find what else uses it and could be affected. '
                . 'Default: the base branch.',
                'input_schema' => ['type' => 'object', 'properties' => ['repo' => $repo,
                    'text' => ['type' => 'string', 'description' => 'At least 3 characters.'], 'ref' => $ref], 'required' => ['repo', 'text']]],
            ['name' => 'find_implementation', 'description' => 'Find where something is implemented in the code (all repositories): '
                . 'give a screen label ("Re-offer Job"), a URL or path ("/pm/1/2/settings/v2"), a setting/DB column '
                . '(always_show_unplanned) or a function/class name. Labels are followed through their translation key to the '
                . 'templates, JS and PHP that use it; URLs to the route and controller. Returns file:line hits grouped by layer '
                . '(route, controller, helper, template, javascript, app, migration...). Then use read_code to read the relevant '
                . 'parts and explain the flow.',
                'input_schema' => ['type' => 'object', 'properties' => ['term' => ['type' => 'string',
                    'description' => 'Label, URL/path, column or code name to look for.']], 'required' => ['term']]],
            ['name' => 'run_code_checks', 'description' => 'Run the automated checks on the PHP files changed by a ticket branch or '
                . 'commit: PHP syntax, PSR-12 (errors only) and PHPStan level 6, each on the version before and after the change. '
                . 'Only issues the change introduced are reported. Takes about 30-60 seconds.',
                'input_schema' => ['type' => 'object', 'properties' => ['repo' => $repo,
                    'ref' => ['type' => 'string', 'description' => 'Branch (origin/rbr/9610) or commit hash.']], 'required' => ['repo', 'ref']]],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function findCodeChanges(array $input): array
    {
        $ticket = strtoupper(trim((string) ($input['ticket'] ?? '')));
        if (!preg_match('/^[A-Z][A-Z0-9_]+-\d+$/', $ticket)) {
            throw new \InvalidArgumentException('ticket must look like RBR-9610.');
        }
        $changes = $this->mirror->findChanges($ticket);
        $stale = $this->staleNote();
        if (empty($changes)) {
            return ['note' => "No branch or commit found for $ticket in " . implode(', ', $this->mirror->names())
                . '. The fix may not be pushed yet, or the branch is named differently.' . $stale];
        }
        $rows = [];
        $text = '';
        foreach ($changes as $change) {
            $own = 0;
            $commits = [];
            foreach ($change['commits'] as $commit) {
                // On a branch named after the ticket, a commit without any ticket key is the ticket's own work; only
                // commits naming another ticket key are marked [other].
                $mine = (bool) preg_match('/' . preg_quote($ticket, '/') . '(?!\d)/i', $commit)
                    || ($change['branch'] !== '' && !preg_match('/\b[A-Z][A-Z0-9_]+[- ]\d+/i', substr($commit, (int) strpos($commit, ': ') + 2)));
                $own += $mine ? 1 : 0;
                $commits[] = ($mine ? '[this ticket] ' : '[other] ') . $commit;
            }
            $merged = empty($change['merged_into']) ? ($change['branch'] === '' ? 'n/a' : 'no')
                : implode(', ', array_map(function ($ref) {
                    return (string) preg_replace('#^origin/#', '', $ref);
                }, $change['merged_into']));
            $rows[] = [$change['repo'], $change['branch'] ?: '(no branch)', $merged, count($change['commits']) . " ($own for $ticket)"];
            $text .= "\n\n## {$change['repo']} " . ($change['branch'] ?: '(commits without ticket branch)')
                . ' (base ' . $change['base'] . ', merged into: ' . $merged . ")\nCommits:\n" . implode("\n", $commits)
                . ($change['files'] !== '' ? "\nFiles changed by the branch:\n" . $change['files'] : '');
        }
        return [
            'title' => "Code changes for $ticket",
            'columns' => ['repo', 'branch', 'merged into', 'commits'],
            'rows' => $rows,
            'truncated' => false,
            'note' => self::cut(ltrim($text) . $stale . "\n\nUse get_code_diff per file (or per commit hash for [this ticket] commits).", 'too many files'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function getCodeDiff(array $input): array
    {
        $path = isset($input['path']) && $input['path'] !== '' ? (string) $input['path'] : null;
        $diff = $this->mirror->diff((string) ($input['repo'] ?? ''), (string) ($input['ref'] ?? ''), $path);
        if (trim($diff) === '') {
            return ['note' => 'No changes found for this ref' . ($path ? " in $path" : '') . '.'];
        }
        return ['note' => self::cut($diff, 'diff too large; ask for one file with path')];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function readCode(array $input): array
    {
        $repo = (string) ($input['repo'] ?? '');
        $ref = (string) ($input['ref'] ?? '') ?: $this->mirror->baseRef($repo);
        $path = (string) ($input['path'] ?? '');
        $content = $this->mirror->show($repo, $ref, $path);
        if ($content === null) {
            throw new \InvalidArgumentException('File not found at ' . $ref . '.');
        }
        $lines = explode("\n", $content);
        $start = max(1, (int) ($input['start_line'] ?? 1));
        $end = min(count($lines), (int) ($input['end_line'] ?? $start + self::MAX_LINES - 1), $start + self::MAX_LINES - 1);
        $out = [];
        for ($i = $start; $i <= $end; $i++) {
            $out[] = $i . ': ' . $lines[$i - 1];
        }
        return ['note' => "$path at $ref, lines $start-$end of " . count($lines) . ":\n" . self::cut(implode("\n", $out), 'ask for fewer lines')];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function searchCode(array $input): array
    {
        $text = trim((string) ($input['text'] ?? ''));
        if (strlen($text) < 3) {
            throw new \InvalidArgumentException('Search text must be at least 3 characters.');
        }
        $ref = isset($input['ref']) && $input['ref'] !== '' ? (string) $input['ref'] : null;
        $matches = $this->mirror->search((string) ($input['repo'] ?? ''), $text, $ref);
        return ['note' => empty($matches) ? "No matches for \"$text\"." : count($matches) . " match(es) (max 80):\n" . implode("\n", $matches)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function runCodeChecks(array $input): array
    {
        $result = $this->checks->run((string) ($input['repo'] ?? ''), (string) ($input['ref'] ?? ''));
        $rows = [];
        $details = [];
        foreach ($result['files'] as $file) {
            $rows[] = [$file['file'], $file['syntax'], count($file['new_psr12_errors']), count($file['new_phpstan_errors'])];
            foreach (['new_psr12_errors' => 'PSR-12', 'new_phpstan_errors' => 'PHPStan'] as $key => $label) {
                foreach (array_slice($file[$key], 0, 10) as $message) {
                    $details[] = "{$file['file']} [$label] $message";
                }
            }
        }
        return [
            'title' => 'Automated checks: ' . ($input['ref'] ?? ''),
            'columns' => ['file', 'syntax', 'new PSR-12 errors', 'new PHPStan errors'],
            'rows' => $rows,
            'truncated' => false,
            'note' => $result['summary'] . (empty($details) ? '' : "\n" . implode("\n", $details)),
        ];
    }

    /**
     * "Where is X implemented?": a label is followed through its translation key (locales/en.yml) to the templates and
     * code that use the key; a URL to its route; anything else is searched as text. Hits are grouped by layer.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function findImplementation(array $input): array
    {
        $term = trim((string) ($input['term'] ?? ''));
        if (mb_strlen($term) < 3 || mb_strlen($term) > 200) {
            throw new \InvalidArgumentException('term must be 3 to 200 characters.');
        }
        $searches = [];
        $notes = [];
        $segments = [];
        if (preg_match('~^(https?://[^/]+)?(/[^\s?#]*)~', $term, $match)) {
            // URL: routes use placeholders (/:id), so search the static segments.
            $segments = array_values(array_filter(explode('/', $match[2]), function ($segment) {
                return $segment !== '' && !ctype_digit($segment);
            }));
            foreach ($segments as $segment) {
                $searches[] = ['text' => "/$segment", 'via' => "route segment /$segment", 'only' => '#^routes/#'];
            }
            $notes[] = 'URL segments searched in routes: ' . implode(', ', $segments) . '.';
        } else {
            $searches[] = ['text' => $term, 'via' => 'text', 'only' => null];
            $keys = $this->translationKeys($term);
            foreach ($keys as $key) {
                $searches[] = ['text' => $key, 'via' => "translation key $key", 'only' => null];
            }
            if (!empty($keys)) {
                $notes[] = 'Translation keys with this text in ' . self::LOCALES . ': ' . implode(', ', $keys) . '.';
            }
        }
        $rows = [];
        $seen = [];
        $this->collect($searches, $rows, $seen);
        // A project setting label leads to its definition in ProjectSettings ('id' => column); follow the column too.
        $columns = $this->settingColumns($rows);
        if (!empty($columns)) {
            $notes[] = 'Project setting column(s) for this label: ' . implode(', ', $columns) . '.';
            $this->collect(array_map(function ($column) {
                return ['text' => $column, 'via' => "setting column $column", 'only' => null];
            }, $columns), $rows, $seen);
        }
        // For a URL the best route matches the most segments; keep only routes that match at least half of them.
        foreach ($rows as &$row) {
            $row['matched'] = 0;
            foreach ($segments as $segment) {
                $row['matched'] += (int) (strpos($row['code'], "/$segment") !== false);
            }
        }
        unset($row);
        if (!empty($segments)) {
            $rows = array_values(array_filter($rows, function ($row) use ($segments) {
                return $row['matched'] * 2 >= count($segments);
            }));
        }
        $order = array_flip(['route', 'controller', 'helper', 'service/model', 'plugin', 'template', 'javascript', 'app', 'migration', 'translation', 'other']);
        usort($rows, function ($a, $b) use ($order) {
            return [$order[$a['layer']], -$a['matched'], $a['repo'], $a['file'], $a['line']]
                <=> [$order[$b['layer']], -$b['matched'], $b['repo'], $b['file'], $b['line']];
        });
        $rows = array_map(function ($row) {
            unset($row['matched']);
            return $row;
        }, $rows);
        $truncated = count($rows) > self::MAX_ROWS;
        return [
            'title' => 'Where "' . mb_substr($term, 0, 50) . '" is implemented',
            'columns' => ['layer', 'repo', 'file', 'line', 'found_via', 'code'],
            'rows' => array_slice($rows, 0, self::MAX_ROWS),
            'truncated' => $truncated,
            'note' => implode(' ', $notes) . ' ' . count($rows) . ' hits' . ($truncated ? ' (first ' . self::MAX_ROWS . ' shown)' : '') . '.'
                . (empty($rows) ? ' Try a shorter or different term (e.g. the setting column name, or one word of the label).' : '')
                . $this->staleNote(),
        ];
    }

    /**
     * Runs the searches in every repository and adds new hits to $rows; other languages than English are skipped.
     *
     * @param array<int, array{text: string, via: string, only: ?string}> $searches
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, bool> $seen
     */
    private function collect(array $searches, array &$rows, array &$seen): void
    {
        foreach ($searches as $search) {
            foreach ($this->mirror->names() as $repo) {
                foreach ($this->mirror->search($repo, $search['text'], null, 60) as $hit) {
                    $parts = explode(':', $hit, 3);
                    if (count($parts) < 3 || ($search['only'] !== null && !preg_match($search['only'], $parts[0]))) {
                        continue;
                    }
                    if (preg_match('#(^|/)locales/(?!en\.yml$)#', $parts[0])) {
                        continue;
                    }
                    $id = "$repo/{$parts[0]}:{$parts[1]}";
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $rows[] = ['layer' => self::layer($repo, $parts[0]), 'repo' => $repo, 'file' => $parts[0], 'line' => (int) $parts[1],
                        'found_via' => $search['via'], 'code' => mb_substr(trim($parts[2]), 0, 160)];
                }
            }
        }
    }

    /**
     * Columns of the project settings whose label was found: in Helper/ProjectSettings.php each setting is
     * ['id' => '<checklists column>', 'label' => $translator->trans('<key>'), ...].
     *
     * @param array<int, array<string, mixed>> $rows
     * @return string[]
     */
    private function settingColumns(array $rows): array
    {
        $file = 'src/REX/Backoffice/Helper/ProjectSettings.php';
        $lines = null;
        $columns = [];
        foreach ($rows as $row) {
            if ($row['repo'] !== 'backoffice' || $row['file'] !== $file || strpos($row['code'], "'label'") === false) {
                continue;
            }
            if ($lines === null) {
                $lines = explode("\n", (string) $this->mirror->show('backoffice', $this->mirror->baseRef('backoffice'), $file));
            }
            for ($i = $row['line'] - 2; $i >= max(0, $row['line'] - 4); $i--) {
                if (preg_match("/'id'\s*=>\s*'([a-z0-9_]+)/", $lines[$i] ?? '', $match)) {
                    $columns[] = $match[1];
                    break;
                }
            }
        }
        return array_values(array_unique($columns));
    }

    /**
     * Keys in the backoffice en.yml whose text contains $term (case-insensitive).
     *
     * @return string[]
     */
    private function translationKeys(string $term): array
    {
        if (!in_array('backoffice', $this->mirror->names(), true)) {
            return [];
        }
        $yaml = $this->mirror->show('backoffice', $this->mirror->baseRef('backoffice'), self::LOCALES);
        $keys = [];
        foreach (explode("\n", (string) $yaml) as $line) {
            if (preg_match('/^([A-Za-z0-9_.\-]+):\s*(.+)$/', $line, $match) && mb_stripos($match[2], $term) !== false) {
                $keys[] = $match[1];
                if (count($keys) >= self::MAX_KEYS) {
                    break;
                }
            }
        }
        return $keys;
    }

    private static function layer(string $repo, string $file): string
    {
        if (in_array($repo, ['app_api', 'web_app'], true) && !preg_match('#(^|/)migrations/#', $file)) {
            return 'app';
        }
        foreach (self::LAYERS as $pattern => $layer) {
            if (preg_match($pattern, $file)) {
                return $layer;
            }
        }
        return 'other';
    }

    /** A warning when a repository was not fetched recently: the answer must say the code may be behind. */
    private function staleNote(): string
    {
        $note = '';
        foreach ($this->mirror->staleRepos() as $repo => $lastFetch) {
            $note .= "\nWarning: $repo was last fetched $lastFetch; newer branches may be missing. Mention this in the report.";
        }
        return $note;
    }

    private static function cut(string $text, string $hint): string
    {
        return strlen($text) <= self::MAX_CHARS ? $text : substr($text, 0, self::MAX_CHARS) . "\n... [cut off: $hint]";
    }

    /**
     * Compact JSON of a tool result for the model, as REX's ToolRegistry makes it.
     *
     * @param array<string, mixed> $output
     */
    private static function forModel(array $output): string
    {
        $data = [];
        if (isset($output['rows'])) {
            $data = ['title' => $output['title'], 'row_count' => count($output['rows']), 'columns' => $output['columns'],
                'rows' => array_map('array_values', array_slice($output['rows'], 0, self::ROWS_FOR_MODEL))];
        }
        if (isset($output['note'])) {
            $data['note'] = $output['note'];
        }
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
