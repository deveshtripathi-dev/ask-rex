<?php

namespace AskRex\Knowledge;

use AskRex\Engine\ConversationStore;
use AskRex\Engine\ModelClient;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Checks a draft module summary against the code and the database and corrects it, so it can be approved without a
 * person: names are looked up (CodeFacts::check), labels get code evidence, and one model call fixes or removes what
 * the code contradicts and lists what it cannot settle (doubts). The result passes when, after the correction, every
 * name exists and there are no doubts. A port of REX's Assistant\Knowledge\SummaryVerifier (same prompt and rules).
 */
class SummaryVerifier
{
    private const SYSTEM = <<<'TEXT'
You check a knowledge summary of one module of the REX backoffice / field app against the code and the database,
which show how REX works NOW. The summary was written from Jira tickets, and tickets can mislead:
- A bug ticket (kind bug, resolution Done) REPORTS WRONG behaviour that was then fixed. Its title often states the
  problem ("Metadata visibility in QC is affected by client portal settings"). The fixed behaviour is the opposite.
  Never keep the reported problem as a rule.
- A feature ticket describes the plan; what was built can differ.

You get: the summary, the cited tickets (kind, resolution, title), facts read from the module's code at the main
branch (files, rights, config keys, UI option flags, tables and columns), and evidence per name or label (where it
is found in the code, EXISTS, or NOT FOUND). A name marked EXISTS is real even when it is not in the module's code
facts (rights and tables are often used in other files): never remove or replace it.
The database names are swapped against the screen names: campaign = `projects`, project = `checklists`. Never change
that mapping.

Do this:
1. Correct every statement the code facts or evidence contradict. Remove options, settings, rights, tables, columns
   or screens that are NOT FOUND in the code, unless the statement clearly says it was only planned.
2. Rewrite statements that repeat a bug report as if it were a rule into the fixed behaviour, or remove them.
3. Use correct DB names from the facts (e.g. flow nodes are `checklist_floweditor_nodes`, activities `checklist_items`).
4. You may add a short fact that the code facts show directly and that a user can see or set (e.g. the real options of
   a node), cited as (code). Do not add internal names that mean nothing to a user (component flags, CSS, helpers).
5. Keep the sections, the ticket references and the length (at most 700 words). Do not invent anything.

Answer with JSON only:
{"summary": "<the corrected summary, Markdown>",
 "corrections": ["<what you changed and why, one line each>"],
 "doubts": ["<a statement where tickets and code disagree and you cannot tell which is right, and why>"]}
Doubts are only real conflicts you could not settle; a statement supported by a ticket and not contradicted by the code
is fine. An empty list means the summary can be published.
TEXT;

    private ModelClient $client;
    private ConversationStore $conversations;
    private CodeFacts $facts;

    public function __construct(ModelClient $client, ConversationStore $conversations, CodeFacts $facts)
    {
        $this->client = $client;
        $this->conversations = $conversations;
        $this->facts = $facts;
    }

    /**
     * @param string[] $givenTickets keys of the tickets the summary was written from (with those cited in the approved
     *                               summary it was given); a cited ticket not among them is a doubt. Empty: not checked.
     * @param string[] $projects Jira project keys of ticket references (RD, RBR, ...), so "UTF-8" is no ticket
     * @return array{summary: string, passed: bool, corrections: string[], doubts: string[], missing: string[]}
     */
    public function verify(string $module, string $summary, int $conversationId, int $userId, array $givenTickets = [], array $projects = []): array
    {
        $names = $this->facts->check($summary);
        $labels = $this->facts->labelEvidence($summary);
        $evidence = [];
        foreach ($names['missing'] as $name) {
            $evidence[] = "- `$name`: NOT FOUND in code or database";
        }
        foreach ($names['found'] as $name => $hits) {
            $evidence[] = "- `$name`: EXISTS: " . implode(' | ', $hits);
        }
        foreach ($labels as $label => $hits) {
            $evidence[] = "- \"$label\": " . (empty($hits) ? 'NOT FOUND in code (also not in the translations)' : implode(' | ', $hits));
        }
        $prompt = "Module: " . Modules::ALL[$module]['name'] . "\n\nSUMMARY:\n$summary\n\nCITED TICKETS:\n" . $this->citedTickets($summary)
            . "\n\nCODE FACTS:\n" . $this->facts->facts($module) . "\n\nEVIDENCE PER NAME AND LABEL:\n" . (implode("\n", $evidence) ?: '(none)');

        $this->conversations->append($conversationId, $userId, 'user', [['type' => 'text', 'text' => "Code check of the $module summary"]], null);
        $response = $this->client->createMessage([['type' => 'text', 'text' => self::SYSTEM]], [], [['role' => 'user', 'content' => [['type' => 'text', 'text' => $prompt]]]], false);
        $text = '';
        foreach ($response->content as $block) {
            if (($block->type ?? '') === 'text') {
                $text .= $block->text;
            }
        }
        $this->conversations->append($conversationId, $userId, 'assistant', [['type' => 'text', 'text' => (string) preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $text)]], null, $response->usage ?? null, $response->model ?? null);

        $json = self::json($text);
        if ($json === null || !is_string($json['summary'] ?? null) || mb_strlen(trim($json['summary'])) < 100) {
            return ['summary' => $summary, 'passed' => false, 'corrections' => [], 'doubts' => ['The code check returned no usable answer; review the draft yourself.'], 'missing' => $names['missing']];
        }
        $corrected = JiraSync::withoutSecrets(trim($json['summary']));
        $after = $this->facts->check($corrected);
        $doubts = array_values(array_filter(array_map('strval', (array) ($json['doubts'] ?? []))));
        // The correction itself is checked too: it must not drop names that exist, nor mix up the table names.
        foreach (array_keys($names['found']) as $name) {
            if (mb_stripos($corrected, (string) $name) === false) {
                $doubts[] = "The code check removed `$name`, although it exists (" . $names['found'][$name][0] . '); check that statement.';
            }
        }
        foreach (self::namingErrors($corrected) as $error) {
            $doubts[] = $error;
        }
        // Brain only (not in REX): a ticket the model was not given is a mix-up (FR-170 for RD-170) or an invented source.
        if (!empty($givenTickets)) {
            foreach (self::uncitedTickets($corrected, $givenTickets, $projects) as $key) {
                $doubts[] = "Cites $key, which was not among the tickets given; check that statement and its source.";
            }
        }
        return [
            'summary' => $corrected,
            'passed' => empty($doubts) && empty($after['missing']),
            'corrections' => array_values(array_filter(array_map('strval', (array) ($json['corrections'] ?? [])))),
            'doubts' => $doubts,
            'missing' => $after['missing'],
        ];
    }

    /**
     * The screen names are swapped in the database: campaign = `projects`, project = `checklists`. A model easily
     * mixes them up, so a project next to `projects` or a campaign next to `checklists` is flagged.
     *
     * @return string[]
     */
    public static function namingErrors(string $text): array
    {
        $errors = [];
        $checks = [
            '/\bprojects?\b[^`.\n]{0,25}`projects`/i' => 'A project is DB `checklists`, not `projects` (that is the campaign)',
            '/\bcampaigns?\b[^`.\n]{0,25}`checklists`/i' => 'A campaign is DB `projects`, not `checklists` (that is the project)',
        ];
        foreach ($checks as $pattern => $message) {
            if (preg_match($pattern, $text, $match)) {
                $errors[] = "$message: \"" . trim($match[0]) . '"';
            }
        }
        return $errors;
    }

    /**
     * Ticket keys a text cites that are not in $given (case-insensitive), only of the given Jira projects.
     *
     * @param string[] $given
     * @param string[] $projects
     * @return string[]
     */
    public static function uncitedTickets(string $text, array $given, array $projects): array
    {
        if (empty($projects)) {
            return [];
        }
        $pattern = '/\b((?:' . implode('|', array_map(function ($project) {
            return preg_quote($project, '/');
        }, $projects)) . ')-\d+)\b/';
        preg_match_all($pattern, $text, $keys);
        $given = array_fill_keys(array_map('strtoupper', $given), true);
        return array_values(array_filter(array_unique($keys[1]), function ($key) use ($given) {
            return !isset($given[strtoupper($key)]);
        }));
    }

    /**
     * Ticket keys a text cites, of the given Jira projects.
     *
     * @param string[] $projects
     * @return string[]
     */
    public static function citedKeys(string $text, array $projects): array
    {
        return self::uncitedTickets($text, [], $projects);
    }

    private function citedTickets(string $summary): string
    {
        preg_match_all('/\b([A-Z][A-Z0-9]+-\d+)\b/', $summary, $keys);
        $keys = array_unique($keys[1]);
        if (empty($keys)) {
            return '(none)';
        }
        $lines = [];
        foreach (DB::table('ai_knowledge')->whereIn('jira_key', $keys)->get(['jira_key', 'kind', 'resolution', 'title']) as $row) {
            $lines[] = "- {$row->jira_key} ({$row->kind}, " . ($row->resolution ?? 'no resolution') . "): {$row->title}";
        }
        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function json(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false) {
            return null;
        }
        $json = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($json) ? $json : null;
    }
}
