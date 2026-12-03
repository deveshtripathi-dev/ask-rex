<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Module summaries of the Ask REX knowledge base (ai_module_summaries): drafts written by SummaryBuilder, reviewed
 * with bin/knowledge.php summaries. Per module at most one approved summary (the one Ask REX uses) and one open draft.
 * A port of REX's Assistant\Knowledge\ModuleSummaries.
 */
class ModuleSummaries
{
    /** A module needs a summary once it has this many tickets. */
    public const MIN_TICKETS = 3;

    private KnowledgeSettings $settings;

    public function __construct(KnowledgeSettings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Every module with its tickets, approved summary and open draft.
     *
     * @return array<int, array<string, mixed>>
     */
    public function overview(): array
    {
        $tickets = [];
        $resolutions = $this->settings->resolutions();
        // Only built tickets, the same ones SummaryBuilder reads: a new duplicate must not trigger a rebuild.
        foreach (
            DB::table('ai_knowledge_modules AS m')->join('ai_knowledge AS k', 'k.jira_key', '=', 'm.jira_key')
                ->where('k.hidden', 0)
                ->where(function ($query) use ($resolutions) {
                    $query->whereNull('k.resolution')->orWhereIn('k.resolution', $resolutions);
                })
                ->groupBy('m.module_key')
                ->selectRaw('m.module_key, COUNT(*) AS tickets, MAX(k.jira_updated_at) AS newest')->get() as $row
        ) {
            $tickets[$row->module_key] = $row;
        }
        $rows = [];
        foreach (Modules::ALL as $key => $module) {
            $approved = $this->approved($key);
            $draft = $this->draft($key);
            $newest = $tickets[$key]->newest ?? null;
            $rows[] = [
                'key' => $key,
                'name' => $module['name'],
                'tickets' => (int) ($tickets[$key]->tickets ?? 0),
                'newest_ticket_at' => $newest,
                'approved' => $approved,
                'draft' => $draft,
                'needs_rebuild' => $this->needsRebuild($key, (int) ($tickets[$key]->tickets ?? 0), $newest),
            ];
        }
        return $rows;
    }

    /**
     * Module keys whose summary is missing or older than their newest ticket, oldest summary first.
     *
     * @return string[]
     */
    public function modulesToRebuild(): array
    {
        $due = [];
        foreach ($this->overview() as $row) {
            if ($row['needs_rebuild']) {
                $latest = $row['draft'] ?? $row['approved'];
                $due[$row['key']] = $latest === null ? '' : (string) $latest['created_at'];
            }
        }
        asort($due);
        return array_keys($due);
    }

    private function needsRebuild(string $key, int $tickets, ?string $newest): bool
    {
        if ($tickets < self::MIN_TICKETS) {
            return false;
        }
        // A rejected draft counts too: it is only rebuilt when new tickets came in after it.
        $covered = DB::table('ai_module_summaries')->where('module_key', $key)->whereIn('status', ['draft', 'approved', 'rejected'])
            ->max('newest_ticket_at');
        return $covered === null || ($newest !== null && $newest > (string) $covered);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function approved(string $module): ?array
    {
        return $this->one($module, 'approved');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function draft(string $module): ?array
    {
        return $this->one($module, 'draft');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = DB::table('ai_module_summaries')->where('id', $id)->first();
        return $row === null ? null : (array) $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function one(string $module, string $status): ?array
    {
        $row = DB::table('ai_module_summaries')->where('module_key', $module)->where('status', $status)->orderByDesc('id')->first();
        return $row === null ? null : (array) $row;
    }

    /**
     * Stores a new draft; an open draft of the module is archived.
     *
     * @param string[] $tickets
     * @param array<string, string[]> $checkNotes corrections, doubts and missing names of the code check
     */
    public function saveDraft(
        string $module,
        string $summary,
        array $tickets,
        ?string $newestTicketAt,
        ?string $model,
        ?int $conversationId,
        ?int $userId,
        ?string $checkStatus = null,
        array $checkNotes = []
    ): int {
        DB::table('ai_module_summaries')->where('module_key', $module)->where('status', 'draft')->update(['status' => 'archived']);
        $version = (int) DB::table('ai_module_summaries')->where('module_key', $module)->max('version') + 1;
        return (int) DB::table('ai_module_summaries')->insertGetId([
            'module_key' => $module,
            'version' => $version,
            'status' => 'draft',
            'summary' => $summary,
            'built_from' => implode(', ', $tickets),
            'newest_ticket_at' => $newestTicketAt,
            'model' => $model === null ? null : mb_substr($model, 0, 64),
            'check_status' => $checkStatus,
            'check_notes' => empty($checkNotes) ? null : json_encode($checkNotes, JSON_UNESCAPED_UNICODE),
            'conversation_id' => $conversationId,
            'created_by' => $userId,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Approves a draft, optionally with the reviewer's edited text; the module's previous approved summary is archived.
     */
    public function approve(int $id, int $userId, ?string $editedSummary): void
    {
        $draft = $this->find($id);
        if ($draft === null || $draft['status'] !== 'draft') {
            throw new \InvalidArgumentException('This draft was already reviewed or does not exist.');
        }
        $edited = $editedSummary !== null && trim($editedSummary) !== '' && trim($editedSummary) !== trim((string) $draft['summary']);
        DB::connection()->transaction(function () use ($draft, $id, $userId, $edited, $editedSummary) {
            DB::table('ai_module_summaries')->where('module_key', $draft['module_key'])->where('status', 'approved')->update(['status' => 'archived']);
            DB::table('ai_module_summaries')->where('id', $id)->update([
                'status' => 'approved',
                'summary' => $edited ? trim((string) $editedSummary) : $draft['summary'],
                'edited' => $edited ? 1 : 0,
                'reviewed_by' => $userId,
                'reviewed_at' => gmdate('Y-m-d H:i:s'),
            ]);
        });
    }

    /**
     * Approves a draft that passed the code check, without a person (reviewed_by stays empty).
     */
    public function approveAutomatically(int $id): void
    {
        $draft = $this->find($id);
        if ($draft === null || $draft['status'] !== 'draft' || $draft['check_status'] !== 'passed') {
            throw new \InvalidArgumentException('Only a draft that passed the code check can be approved automatically.');
        }
        DB::connection()->transaction(function () use ($draft, $id) {
            DB::table('ai_module_summaries')->where('module_key', $draft['module_key'])->where('status', 'approved')->update(['status' => 'archived']);
            DB::table('ai_module_summaries')->where('id', $id)->update([
                'status' => 'approved',
                'auto_approved' => 1,
                'reviewed_at' => gmdate('Y-m-d H:i:s'),
                'review_note' => 'Approved automatically: checked against the code and the database.',
            ]);
        });
    }

    public function reject(int $id, int $userId, string $note): void
    {
        $draft = $this->find($id);
        if ($draft === null || $draft['status'] !== 'draft') {
            throw new \InvalidArgumentException('This draft was already reviewed or does not exist.');
        }
        DB::table('ai_module_summaries')->where('id', $id)->update([
            'status' => 'rejected',
            'reviewed_by' => $userId,
            'reviewed_at' => gmdate('Y-m-d H:i:s'),
            'review_note' => mb_substr(trim($note), 0, 500),
        ]);
    }

    /**
     * Line-by-line differences between two texts: [type, line], type same / added / removed.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function diff(string $old, string $new): array
    {
        $a = explode("\n", str_replace("\r", '', $old));
        $b = explode("\n", str_replace("\r", '', $new));
        $n = count($a);
        $m = count($b);
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $diff = [];
        for ($i = 0, $j = 0; $i < $n || $j < $m;) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $diff[] = ['same', $a[$i++]];
                $j++;
            } elseif ($j < $m && ($i >= $n || $lcs[$i][$j + 1] >= $lcs[$i + 1][$j])) {
                $diff[] = ['added', $b[$j++]];
            } else {
                $diff[] = ['removed', $a[$i++]];
            }
        }
        return $diff;
    }
}
