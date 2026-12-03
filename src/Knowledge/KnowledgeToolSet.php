<?php

namespace AskRex\Knowledge;

use AskRex\Engine\ToolSetInterface;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Runs the knowledge tools (search_knowledge, get_module_knowledge) on the brain's shared knowledge base instead of
 * the REX server's copy. The door still decides who may use them: they run here only when the door offers them to this
 * user (REX right ai.knowledge.right), with the door's own description and input schema. A ticket that is not in the
 * brain (not synced yet) is read by the door, which reads it live from Jira.
 */
class KnowledgeToolSet implements ToolSetInterface
{
    private const TOOLS = ['search_knowledge', 'get_module_knowledge'];
    private const MAX_RESULTS = 10;
    private const MAX_CONTENT = 12000;
    private const LATEST_TICKETS = 12;
    private const ROWS_FOR_MODEL = 100;

    private ToolSetInterface $door;
    private KnowledgeSettings $settings;
    private KnowledgeSearch $search;
    /** @var array<string, string>|null module key => name, from the door's get_module_knowledge description */
    private ?array $moduleNames = null;

    public function __construct(ToolSetInterface $door, KnowledgeSettings $settings, KnowledgeSearch $search)
    {
        $this->door = $door;
        $this->settings = $settings;
        $this->search = $search;
    }

    public function definitions(): array
    {
        return $this->door->definitions();
    }

    public function execute(string $name, array $input): array
    {
        if (!in_array($name, self::TOOLS, true) || !in_array($name, array_column($this->door->definitions(), 'name'), true)) {
            return $this->door->execute($name, $input);
        }
        try {
            if ($name === 'get_module_knowledge') {
                $output = $this->module($input);
            } else {
                $ticket = strtoupper(trim((string) ($input['ticket'] ?? '')));
                $output = $ticket !== '' ? $this->ticket($ticket) : $this->query($input);
                if ($output === null) {
                    return $this->door->execute($name, $input);
                }
            }
        } catch (\InvalidArgumentException $e) {
            return ['content' => $e->getMessage(), 'is_error' => true, 'output' => []];
        }
        return ['content' => self::forModel($output), 'is_error' => false, 'output' => $output];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function query(array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            throw new \InvalidArgumentException('Give query (words to search for) or ticket (e.g. RD-365).');
        }
        $limit = max(1, min(self::MAX_RESULTS, (int) ($input['limit'] ?? 5)));
        $kind = in_array($input['kind'] ?? null, ['feature', 'bug', 'review', 'support'], true) ? (string) $input['kind'] : null;
        $module = isset($input['module']) && $input['module'] !== '' ? (string) $input['module'] : null;
        $includeOld = !empty($input['include_old']);
        $rows = array_map(function (array $row) use ($query) {
            return [
                'ticket' => $row['jira_key'],
                'title' => $row['title'],
                'kind' => $row['kind'],
                'modules' => (string) $row['modules'],
                'changed' => substr((string) $row['jira_updated_at'], 0, 10),
                'age' => self::age((string) $row['jira_updated_at']),
                'newer_related' => (string) $row['newer_related'],
                'excerpt' => self::excerpt((string) $row['content'], $query, $row['best_chunk']),
                'link' => $this->settings->browseUrl((string) $row['jira_key']),
            ];
        }, $this->search->search($query, $kind, $module, $includeOld, $limit));
        $output = ['title' => 'Knowledge base: ' . $query, 'columns' => empty($rows) ? [] : array_keys($rows[0]), 'rows' => $rows,
            'truncated' => false, 'sql' => ''];
        $years = $this->settings->maxAgeYears();
        $output['note'] = empty($rows)
            ? 'No ticket matches. Try other words (the screen name, a setting or table name)'
                . ($includeOld ? '' : ", or include_old for tickets older than $years years") . ', or say you do not know.'
            : 'Results are ordered by match (words and meaning), newer tickets first when equal; only built tickets (not duplicates, '
                . 'declined, won\'t do). Read the most relevant ticket in full with ticket before answering and name it. When a result '
                . 'has newer_related tickets, read the newest too: it may have changed the behaviour.';
        if ($module !== null) {
            $output['note'] .= " Only tickets of module $module: when they do not answer the question, search again without module.";
        }
        return $output;
    }

    /**
     * One ticket in full, or null when it is not in the brain (the door reads it live from Jira).
     *
     * @return array<string, mixed>|null
     */
    private function ticket(string $key): ?array
    {
        if (!preg_match('/^[A-Z][A-Z0-9_]+-\d+$/', $key)) {
            throw new \InvalidArgumentException('ticket must look like RD-365.');
        }
        $row = DB::table('ai_knowledge')->where('jira_key', $key)->where('hidden', 0)->first();
        if ($row === null) {
            return null;
        }
        $modules = implode(',', DB::table('ai_knowledge_modules')->where('jira_key', $key)->orderByDesc('score')->pluck('module_key')->all());
        $notes = [];
        if ($row->resolution !== null && !in_array($row->resolution, $this->settings->resolutions(), true)) {
            $notes[] = "Resolution \"{$row->resolution}\": this was NOT built as described; do not present it as how REX works.";
        }
        if ((string) $row->newer_related !== '') {
            $notes[] = "Newer linked tickets: {$row->newer_related}; they may have changed this, read the newest.";
        }
        return [
            'note' => "{$row->jira_key}: {$row->title} (knowledge base, last changed " . substr((string) $row->jira_updated_at, 0, 10)
                . ', ' . self::age((string) $row->jira_updated_at) . " ago)\n"
                . ($modules !== '' ? "Modules: $modules\n" : '') . implode("\n", $notes) . "\n\n"
                . mb_substr((string) $row->content, 0, self::MAX_CONTENT)
                . ((string) $row->links !== '' ? "\n\nLinked tickets with titles:\n- " . str_replace("\n", "\n- ", (string) $row->links) : ''),
            'link' => ['label' => "Open $key in Jira", 'url' => $this->settings->browseUrl($key)],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function module(array $input): array
    {
        $names = $this->moduleNames();
        $module = (string) ($input['module'] ?? '');
        if (!isset($names[$module])) {
            throw new \InvalidArgumentException('module must be one of: ' . implode(', ', array_keys($names)) . '.');
        }
        $resolutions = $this->settings->resolutions();
        $tickets = DB::connection()->select(
            'SELECT k.jira_key, k.title, k.kind, k.jira_updated_at FROM ai_knowledge k
             JOIN ai_knowledge_modules m ON m.jira_key = k.jira_key AND m.module_key = ?
             WHERE k.hidden = 0 AND (k.resolution IS NULL OR k.resolution IN (' . implode(', ', array_fill(0, count($resolutions), '?')) . '))
             ORDER BY k.jira_updated_at DESC LIMIT ' . self::LATEST_TICKETS,
            array_merge([$module], $resolutions)
        );
        $rows = array_map(function ($row) {
            return ['ticket' => $row->jira_key, 'title' => $row->title, 'kind' => $row->kind,
                'changed' => substr((string) $row->jira_updated_at, 0, 10), 'link' => $this->settings->browseUrl((string) $row->jira_key)];
        }, $tickets);
        $name = $names[$module];
        $summary = DB::table('ai_module_summaries')->where('module_key', $module)->where('status', 'approved')->orderByDesc('version')->first();
        $output = ['title' => "Newest tickets: $name", 'columns' => empty($rows) ? [] : array_keys($rows[0]), 'rows' => $rows,
            'truncated' => false, 'sql' => ''];
        if ($summary === null) {
            $with = [];
            foreach (DB::table('ai_module_summaries')->where('status', 'approved')->distinct()->pluck('module_key')->all() as $key) {
                $with[] = $key . ' (' . ($names[$key] ?? $key) . ')';
            }
            $output['note'] = "No approved summary for $name yet. A feature often belongs to more than one module: if one of these modules "
                . 'with an approved summary covers the question (e.g. a node type that has its own module), call get_module_knowledge for '
                . 'it: ' . (implode(', ', $with) ?: 'none yet') . ". Otherwise use search_knowledge with module $module, and again "
                . 'without module when nothing fits.';
        } else {
            $output['note'] = "Summary of $name (version {$summary->version}, approved " . substr((string) $summary->reviewed_at, 0, 10)
                . ($summary->auto_approved ? ' automatically after the code check' : ' by a reviewer') . ', covers tickets up to '
                . substr((string) $summary->newest_ticket_at, 0, 10) . '). Answer from it and name the tickets it cites; a newer '
                . "ticket in the list below may have changed something since.\n\n" . $summary->summary;
        }
        return $output;
    }

    /** @return array<string, string> */
    private function moduleNames(): array
    {
        if ($this->moduleNames === null) {
            $this->moduleNames = [];
            foreach ($this->door->definitions() as $tool) {
                if ($tool['name'] === 'get_module_knowledge') {
                    foreach ((array) ($tool['input_schema']['properties']['module']['enum'] ?? []) as $key) {
                        $this->moduleNames[(string) $key] = (string) $key;
                    }
                    preg_match_all('/([a-z_]+) \(([^)]+)\)/', (string) $tool['description'], $matches, PREG_SET_ORDER);
                    foreach ($matches as $match) {
                        if (isset($this->moduleNames[$match[1]])) {
                            $this->moduleNames[$match[1]] = $match[2];
                        }
                    }
                }
            }
        }
        return $this->moduleNames;
    }

    /**
     * About 400 characters around the first query word found; when no word occurs (found on meaning only), the start
     * of the chunk that matched.
     */
    private static function excerpt(string $content, string $query, ?string $bestChunk): string
    {
        foreach (preg_split('/\s+/', $query) ?: [] as $word) {
            if (mb_strlen($word) >= 2 && ($position = mb_stripos($content, $word)) !== false) {
                $start = max(0, $position - 150);
                return ($start > 0 ? '...' : '') . trim((string) preg_replace('/\s+/', ' ', mb_substr($content, $start, 400))) . '...';
            }
        }
        return trim((string) preg_replace('/\s+/', ' ', mb_substr($bestChunk ?? $content, 0, 400))) . '...';
    }

    /** "3 months", "2 years" since a Jira change time (UTC). */
    private static function age(string $changed): string
    {
        $days = (int) floor((time() - (int) strtotime($changed . ' UTC')) / 86400);
        if ($days < 60) {
            return max(0, $days) . ' days';
        }
        return $days < 730 ? (int) floor($days / 30) . ' months' : (int) floor($days / 365) . ' years';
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
        foreach (['note', 'link'] as $key) {
            if (isset($output[$key])) {
                $data[$key] = $output[$key];
            }
        }
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
