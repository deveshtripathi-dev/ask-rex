<?php

namespace AskRex\Engine;

/**
 * Free stand-in for Claude, for testing without an API key (ai.provider = "demo", or automatically
 * when keys.anthropic is empty and environment.debug is on).
 *
 * It picks a tool from keywords in the question and returns the same response shape as the
 * Messages API, so the panel, tools, permissions, tables, CSV export and links can all be tested.
 * It does not understand language: phrasing that misses the keywords gets a help text.
 */
class DemoClient implements ModelClient
{
    /** @var string[] Names of the tools offered in the current request */
    private $toolNames = [];

    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object
    {
        $this->toolNames = array_column($tools, 'name');
        $last = json_decode(json_encode(end($messages)), true);
        $results = array_filter($last['content'], function ($block) {
            return ($block['type'] ?? '') === 'tool_result';
        });
        if (!empty($results) || !$allowTools) {
            return $this->text($this->summary($results));
        }

        $text = '';
        foreach ($last['content'] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        $call = $this->route($text);
        if ($call === null) {
            return $this->text($this->help());
        }
        return (object) [
            'content' => [(object) ['type' => 'tool_use', 'id' => 'toolu_demo_' . bin2hex(random_bytes(8)), 'name' => $call[0], 'input' => (object) $call[1]]],
            'stop_reason' => 'tool_use',
            'model' => 'demo',
            'usage' => (object) ['input_tokens' => 0, 'output_tokens' => 0],
        ];
    }

    /**
     * @return array{0: string, 1: array}|null Tool name and input
     */
    private function route(string $text): ?array
    {
        // The controller prefixes "[Current page: ..., project 45 "Name" in campaign 12 "Name"]".
        $filters = [];
        if (preg_match('/^\[[^\]]*\bproject (\d+)/', $text, $m)) {
            $filters['project_ids'] = [(int) $m[1]];
        } elseif (preg_match('/^\[[^\]]*\bcampaign (\d+)/', $text, $m)) {
            $filters['campaign_id'] = (int) $m[1];
        }
        $question = trim(preg_replace('/^\[[^\]]*\]\s*/', '', $text));
        $q = strtolower($question);
        $filters += $this->dates($q);

        if (preg_match('/\b([A-Z][A-Z0-9_]+-\d+)\b/', $question, $m) && in_array('get_jira_ticket', $this->toolNames, true)) {
            return ['get_jira_ticket', ['key' => $m[1]]];
        }
        if (preg_match('/^\s*(select|with)\b/', $q)) {
            return ['run_sql', ['sql' => $question, 'title' => 'Query result']];
        }
        if (preg_match('/\b(find|search|look up)\b\s+(client|campaign|project|activity|location|user)s?\s*(.*)$/', $q, $m)) {
            return ['search_entities', ['type' => $m[2], 'query' => trim($m[3], " \"'?")]];
        }
        $pageRequest = '/\b(go to|take me to|link to)\b|^open (the )?(quality|qc|visit overview|dashboard|project page|invites page|calls page)/';
        if (preg_match($pageRequest, $q) && !empty($filters['project_ids'])) {
            $page = 'project';
            foreach (['quality' => 'quality_control', 'qc' => 'quality_control', 'invite' => 'planning_invites', 'call' => 'planning_calls', 'visit' => 'visit_overview', 'dashboard' => 'result_dashboard'] as $word => $candidate) {
                if (strpos($q, $word) !== false) {
                    $page = $candidate;
                    break;
                }
            }
            return ['open_page', ['page' => $page, 'project_id' => $filters['project_ids'][0]]];
        }
        if (strpos($q, 'invite') !== false) {
            return ['get_invite_status', $filters + ['group_by' => preg_match('/why|reason|declin/', $q) ? 'decline_reason' : $this->groupBy($q, ['project', 'user', 'week', 'date'], 'invite_status')]];
        }
        if (preg_match('/\b(qc|quality|approv|reject|audit)/', $q)) {
            return ['get_qc_summary', $filters + ['group_by' => preg_match('/why|reason/', $q) ? 'rejected_reason' : $this->groupBy($q, ['user', 'location', 'month', 'week', 'campaign'], 'project')]];
        }
        if (preg_match('/\b(call|calls|planning|planned|assigned|open)\b/', $q)) {
            $input = $filters + ['group_by' => $this->groupBy($q, ['project', 'user', 'location', 'week', 'month', 'date'], 'status')];
            if (preg_match('/\b(open|assigned|finished)\b/', $q, $m)) {
                $input['status'] = $m[1];
                $input['group_by'] = $this->groupBy($q, ['project', 'user', 'location'], 'none');
            }
            return ['get_planning_items', $input];
        }
        if (strpos($q, 'visit') !== false) {
            return ['get_visits', $filters + ['group_by' => $this->groupBy($q, ['user', 'location', 'month', 'week', 'date', 'campaign', 'project'], preg_match('/\b(list|show|latest|recent)\b/', $q) ? 'none' : 'project')]];
        }
        return null;
    }

    /**
     * "per user", "by month", ... => the first matching option, else $default.
     */
    private function groupBy(string $q, array $options, string $default): string
    {
        foreach ($options as $option) {
            if (preg_match('/\b(per|by|each)\s+' . $option . '/', $q)) {
                return $option;
            }
        }
        return $default;
    }

    /**
     * @return array{date_from?: string, date_to?: string}
     */
    private function dates(string $q): array
    {
        $ranges = [
            'yesterday' => ['yesterday', 'yesterday'],
            'today' => ['today', 'today'],
            'last week' => ['monday last week', 'sunday last week'],
            'this week' => ['monday this week', 'today'],
            'last month' => ['first day of last month', 'last day of last month'],
            'this month' => ['first day of this month', 'today'],
            'this year' => ['first day of january this year', 'today'],
        ];
        foreach ($ranges as $phrase => [$from, $to]) {
            if (strpos($q, $phrase) !== false) {
                return ['date_from' => date('Y-m-d', strtotime($from)), 'date_to' => date('Y-m-d', strtotime($to))];
            }
        }
        return [];
    }

    private function summary(array $results): string
    {
        $lines = ['**Demo mode** (no AI is used; answers come from keyword matching).'];
        foreach ($results as $result) {
            if (!empty($result['is_error'])) {
                $lines[] = 'The tool reported an error: ' . $result['content'];
                continue;
            }
            $data = json_decode($result['content'], true) ?: [];
            if (isset($data['title'])) {
                $lines[] = (int) $data['row_count'] === 0
                    ? "I ran **{$data['title']}**: no matching data for these filters."
                    : "I ran **{$data['title']}**: {$data['row_count']} row(s). See the table below.";
            }
            if (isset($data['note'])) {
                $lines[] = $data['note'];
            }
        }
        return implode("\n\n", $lines);
    }

    private function help(): string
    {
        return "**Demo mode** (no AI is used). I only understand keywords. Try for example:\n"
            . "- visits last week per user\n"
            . "- open calls (on a project page)\n"
            . "- invites this month, why declined\n"
            . "- QC approval per user this month\n"
            . "- find project <name>\n"
            . "- open quality control (on a project page)\n"
            . "- a SQL query starting with SELECT, over the v_* views";
    }

    private function text(string $text): object
    {
        return (object) [
            'content' => [(object) ['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'model' => 'demo',
            'usage' => (object) ['input_tokens' => 0, 'output_tokens' => 0],
        ];
    }
}
