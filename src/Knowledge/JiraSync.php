<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Copies finished Jira tickets into the brain's knowledge base (ai_knowledge), the same way REX's JiraKnowledgeSync
 * event and KnowledgeStore do, so tickets synced here and tickets imported from REX look alike. The first run copies
 * all of them, later runs only the tickets changed since the newest stored one per project. Stops after $seconds; the
 * next run continues where it stopped. Run bin/knowledge.php index afterwards to embed the new and changed tickets.
 *
 * Module tags and summaries are not made here yet: synced tickets keep the module links they had (from the import)
 * and new tickets have none until module tagging moves to the brain.
 */
class JiraSync
{
    public const FIELDS = ['summary', 'issuetype', 'status', 'resolution', 'labels', 'parent', 'issuelinks', 'created', 'updated', 'description', 'comment'];
    private const PAGE_SIZE = 50;
    /** Newer linked tickets noted on an older ticket. */
    private const MAX_NEWER = 5;
    private const MAX_DESCRIPTION = 8000;
    private const MAX_COMMENTS = 3;
    private const MAX_COMMENT = 1000;
    /** Ticket key prefix => kind: RD and FR (older feature requests) features, RBR and R3 (REX-3) bugs, SR support answers. */
    private const KINDS = ['RD' => 'feature', 'FR' => 'feature', 'RBR' => 'bug', 'R3' => 'bug', 'TS' => 'review', 'SR' => 'support'];

    private JiraClient $jira;
    private KnowledgeSettings $settings;

    public function __construct(JiraClient $jira, KnowledgeSettings $settings)
    {
        $this->jira = $jira;
        $this->settings = $settings;
    }

    /**
     * @param callable(string): void $progress
     * @return array{saved: int, new: int, linked: int, finished: bool}
     */
    public function run(int $seconds, callable $progress): array
    {
        $started = time();
        $jql = $this->jql($this->lastUpdatedByProject());
        $next = null;
        $saved = 0;
        $new = 0;
        do {
            $page = $this->jira->search($jql, self::FIELDS, $next, self::PAGE_SIZE);
            foreach ($page['issues'] as $issue) {
                $new += $this->save($issue) ? 1 : 0;
                $saved++;
            }
            $next = $page['next'];
            if (!empty($page['issues'])) {
                $last = end($page['issues']);
                $progress("$saved tickets saved, up to " . (string) ($last->key ?? '?'));
            }
        } while ($next !== null && ($seconds <= 0 || time() - $started < $seconds));
        return ['saved' => $saved, 'new' => $new, 'linked' => $saved > 0 ? $this->linkNewer() : 0, 'finished' => $next === null];
    }

    /**
     * JQL for finished tickets, oldest change first. Per project only tickets changed since its newest stored ticket
     * (a day earlier, because JQL dates are in the Jira account's time zone; saving a ticket twice changes nothing);
     * a project without stored tickets is copied in full.
     *
     * @param array<string, string> $sinceByProject project key => change time (UTC) of its newest stored ticket
     */
    public function jql(array $sinceByProject): string
    {
        $quote = function (string $value): string {
            return '"' . $value . '"';
        };
        $projects = [];
        foreach ($this->settings->projects() as $project) {
            $projects[] = isset($sinceByProject[$project])
                ? '(project = ' . $quote($project) . ' AND updated >= "'
                    . gmdate('Y-m-d H:i', (int) strtotime($sinceByProject[$project] . ' UTC') - 86400) . '")'
                : 'project = ' . $quote($project);
        }
        // Sub-tasks ("Reproduce issue", "Commit to GitHub", "Deploy fix") are work steps: the knowledge is in the parent.
        return '(' . implode(' OR ', $projects) . ')'
            . ' AND status in (' . implode(', ', array_map($quote, $this->settings->statuses())) . ')'
            . ' AND issuetype not in subTaskIssueTypes() ORDER BY updated ASC';
    }

    /**
     * Change time (UTC) of the newest stored ticket per Jira project.
     *
     * @return array<string, string>
     */
    public function lastUpdatedByProject(): array
    {
        $rows = DB::table('ai_knowledge')->whereNotNull('jira_updated_at')
            ->selectRaw("SUBSTRING_INDEX(jira_key, '-', 1) AS project, MAX(jira_updated_at) AS newest")->groupBy('project')->get();
        $since = [];
        foreach ($rows as $row) {
            $since[(string) $row->project] = (string) $row->newest;
        }
        return $since;
    }

    /**
     * Stores a ticket from a search page, or updates it; keeps hidden and tagged_at as they are.
     *
     * @return bool true when the ticket is new
     */
    public function save(object $issue): bool
    {
        $row = $this->row($issue);
        if (DB::table('ai_knowledge')->where('jira_key', $row['jira_key'])->exists()) {
            DB::table('ai_knowledge')->where('jira_key', $row['jira_key'])->update($row);
            return false;
        }
        DB::table('ai_knowledge')->insert($row);
        return true;
    }

    /**
     * @return array<string, mixed> an ai_knowledge row
     */
    private function row(object $issue): array
    {
        $fields = $issue->fields;
        $rendered = $issue->renderedFields ?? new \stdClass();
        $key = (string) $issue->key;
        $parent = isset($fields->parent) ? $fields->parent->key . ' ' . ($fields->parent->fields->summary ?? '') : '';
        // links (not searched) keeps the linked tickets' titles for reading; the searched text only their keys, or a
        // feature would outrank its own bug tickets for the words of their titles.
        $links = [];
        $linkKeys = [];
        foreach ($fields->issuelinks ?? [] as $link) {
            $other = $link->outwardIssue ?? $link->inwardIssue ?? null;
            if ($other !== null) {
                $relation = isset($link->outwardIssue) ? ($link->type->outward ?? '') : ($link->type->inward ?? '');
                $links[] = "$relation {$other->key} " . ($other->fields->summary ?? '') . ' (' . ($other->fields->status->name ?? '') . ')';
                $linkKeys[] = "$relation {$other->key}";
            }
        }
        $comments = [];
        $renderedComments = $rendered->comment->comments ?? [];
        foreach (array_slice($fields->comment->comments ?? [], -self::MAX_COMMENTS, null, true) as $index => $comment) {
            $text = JiraClient::htmlToText((string) ($renderedComments[$index]->body ?? ''));
            $comments[] = ($comment->author->displayName ?? '?') . ' (' . substr((string) ($comment->created ?? ''), 0, 10) . '): '
                . mb_substr($text, 0, self::MAX_COMMENT);
        }
        $type = (string) ($fields->issuetype->name ?? '');
        $status = (string) ($fields->status->name ?? '');
        $resolution = isset($fields->resolution->name) ? (string) $fields->resolution->name : null;
        $labels = implode(', ', array_map('strval', (array) ($fields->labels ?? [])));
        $content = "Type: $type. Status: $status." . ($resolution !== null ? " Resolution: $resolution." : '')
            . ($parent !== '' ? " Epic/parent: $parent." : '') . ($labels !== '' ? " Labels: $labels." : '')
            . "\n\n" . mb_substr(JiraClient::htmlToText((string) ($rendered->description ?? '')), 0, self::MAX_DESCRIPTION)
            . (empty($linkKeys) ? '' : "\n\nLinked tickets: " . implode(', ', $linkKeys))
            . (empty($comments) ? '' : "\n\nLast comments:\n- " . implode("\n- ", $comments));
        $prefix = strtoupper((string) strtok($key, '-'));
        return [
            'jira_key' => $key,
            'title' => mb_substr((string) ($fields->summary ?? $key), 0, 255),
            'kind' => self::KINDS[$prefix] ?? mb_strtolower(mb_substr($type, 0, 32)),
            'issue_type' => mb_substr($type, 0, 64),
            'status' => mb_substr($status, 0, 64),
            'resolution' => $resolution === null ? null : mb_substr($resolution, 0, 64),
            'labels' => mb_substr($labels, 0, 500),
            'parent' => mb_substr($parent, 0, 300),
            'links' => implode("\n", $links),
            'keywords' => implode(' ', array_filter([$labels, $parent])),
            'content' => self::withoutSecrets($content),
            'jira_created_at' => self::utc($fields->created ?? null),
            'jira_updated_at' => self::utc($fields->updated ?? null),
            'synced_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * Notes on every ticket which newer tickets link to it (newer = created later), so a search result about an old
     * ticket points to what came after it. Jira shows a link on both tickets, so each ticket's own links are enough.
     *
     * @return int tickets changed
     */
    public function linkNewer(): int
    {
        $tickets = DB::table('ai_knowledge')->get(['jira_key', 'jira_created_at', 'links', 'newer_related']);
        $created = [];
        foreach ($tickets as $ticket) {
            $created[$ticket->jira_key] = (string) $ticket->jira_created_at;
        }
        $changed = 0;
        foreach ($tickets as $ticket) {
            preg_match_all('/\b([A-Z][A-Z0-9_]+-\d+)\b/', (string) $ticket->links, $keys);
            $newer = [];
            foreach (array_unique($keys[1]) as $key) {
                if ($key !== $ticket->jira_key && isset($created[$key]) && $created[$key] > (string) $ticket->jira_created_at) {
                    $newer[$key] = $created[$key];
                }
            }
            arsort($newer);
            $value = empty($newer) ? null : implode(', ', array_slice(array_keys($newer), 0, self::MAX_NEWER));
            if ($value !== $ticket->newer_related) {
                DB::table('ai_knowledge')->where('jira_key', $ticket->jira_key)->update(['newer_related' => $value]);
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * Hides what looks like a credential ("password: x", "api_key=x", long random strings such as API tokens) and
     * email addresses (support tickets name field users and client staff).
     */
    public static function withoutSecrets(string $text): string
    {
        $text = (string) preg_replace('/\b(password|passwd|pwd|api[ _-]?key|api[ _-]?token|access[ _-]?token|secret|token)(\s*[:=]\s*)\S+/i', '$1$2[hidden]', $text);
        $text = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text);
        return (string) preg_replace('/\b(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{40,}\b/', '[hidden]', $text);
    }

    /**
     * @param mixed $value Jira time, e.g. 2026-10-30T09:41:27.128+0000
     */
    private static function utc($value): ?string
    {
        $time = is_string($value) ? strtotime($value) : false;
        return $time === false ? null : gmdate('Y-m-d H:i:s', $time);
    }
}
