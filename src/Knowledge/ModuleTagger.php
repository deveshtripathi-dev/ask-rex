<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Links knowledge base tickets to modules (Modules::ALL) in ai_knowledge_modules, the same way as REX's
 * Assistant\Knowledge\ModuleTagger:
 *  1. code: the files the ticket's commits changed (local git checkouts, when there are any), per module path;
 *  2. text: module words in the ticket title (counts triple) and text; longer phrases are matched first and used up,
 *     so "location meta" counts for Location meta and not again for Locations;
 *  3. link: a ticket without any module gets the modules of its linked tickets.
 * At most MAX_MODULES per ticket. Manual tags are kept. Tickets changed in Jira since they were tagged are tagged again.
 */
class ModuleTagger
{
    private const MAX_MODULES = 3;
    /** A module's share of the ticket's matched files needed for a code tag. */
    private const MIN_FILE_SHARE = 0.25;
    /** Text score needed, and the share of the best module's score. */
    private const MIN_TEXT_SCORE = 3;
    private const MIN_TEXT_SHARE = 0.6;

    /** @var array<int, array{module: string, phrase: string, pattern: string}> longest phrases first */
    private array $phrases = [];
    /** @var string[] Jira projects whose keys are looked for in commit messages */
    private array $projects;

    /**
     * @param string[] $projects
     */
    public function __construct(array $projects)
    {
        $this->projects = $projects;
        foreach (Modules::ALL as $key => $module) {
            foreach ($module['words'] as $word) {
                $this->phrases[] = ['module' => $key, 'phrase' => $word, 'pattern' => '/(?<![a-z0-9_])' . preg_quote($word, '/') . '(?![a-z0-9_])/u'];
            }
        }
        usort($this->phrases, function ($a, $b) {
            return mb_strlen($b['phrase']) <=> mb_strlen($a['phrase']);
        });
    }

    /**
     * Tags the tickets not tagged yet or changed since.
     *
     * @return array{tickets: int, code: int, text: int, link: int, none: int}
     */
    public function tagPending(?CodeFiles $code, int $limit = 10000): array
    {
        $tickets = DB::table('ai_knowledge')
            ->where(function ($query) {
                $query->whereNull('tagged_at')->orWhereColumn('tagged_at', '<', 'jira_updated_at');
            })
            ->orderBy('jira_created_at')->limit($limit)
            ->get(['jira_key', 'title', 'content', 'links', 'jira_created_at']);
        $stats = ['tickets' => count($tickets), 'code' => 0, 'text' => 0, 'link' => 0, 'none' => 0];
        if ($stats['tickets'] === 0) {
            return $stats;
        }
        $files = [];
        if ($code !== null) {
            $since = gmdate('Y-m-d', (int) strtotime((string) $tickets[0]->jira_created_at . ' UTC') - 30 * 86400);
            $files = $code->ticketFiles($this->projects, $since);
        }
        $untagged = [];
        foreach ($tickets as $ticket) {
            $tags = $this->tags($ticket, $files[$ticket->jira_key] ?? []);
            $this->save($ticket->jira_key, $tags);
            foreach (['code', 'text'] as $source) {
                $stats[$source] += in_array($source, array_column($tags, 'source'), true) ? 1 : 0;
            }
            if (empty($tags)) {
                $untagged[] = $ticket;
            }
        }
        foreach ($untagged as $ticket) {
            $tags = $this->linkModules((string) $ticket->links);
            $this->save($ticket->jira_key, $tags);
            $stats[empty($tags) ? 'none' : 'link']++;
        }
        return $stats;
    }

    /**
     * Code and text tags of a ticket (link tags come after all tickets are tagged).
     *
     * @param object $ticket with title and content
     * @param string[] $files "repo/path" changed by the ticket
     * @return array<string, array{source: string, score: float}>
     */
    public function tags(object $ticket, array $files): array
    {
        $tags = $this->codeModules($files);
        foreach ($this->textModules((string) $ticket->title, (string) $ticket->content) as $module => $score) {
            if (!isset($tags[$module]) && count($tags) < self::MAX_MODULES) {
                $tags[$module] = ['source' => 'text', 'score' => $score];
            }
        }
        return $tags;
    }

    /**
     * @param string[] $files "repo/path" changed by the ticket
     * @return array<string, array{source: string, score: float}>
     */
    private function codeModules(array $files): array
    {
        $counts = [];
        $matched = 0;
        foreach ($files as $file) {
            if (preg_match(Modules::IGNORED_PATHS, $file)) {
                continue;
            }
            [$repo, $path] = explode('/', $file, 2) + [1 => ''];
            $hit = false;
            foreach (Modules::ALL as $key => $module) {
                if (!in_array($repo, $module['repos'] ?? Modules::BACKOFFICE_REPOS, true)) {
                    continue;
                }
                foreach ($module['paths'] as $pattern) {
                    if (preg_match($pattern, $path)) {
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                        $hit = true;
                        break;
                    }
                }
            }
            $matched += $hit ? 1 : 0;
        }
        arsort($counts);
        $tags = [];
        foreach (array_slice($counts, 0, self::MAX_MODULES, true) as $key => $count) {
            if ($count / $matched >= self::MIN_FILE_SHARE) {
                $tags[$key] = ['source' => 'code', 'score' => round(10 * $count / $matched, 2)];
            }
        }
        return $tags;
    }

    /**
     * @return array<string, float> module => score, best first
     */
    public function textModules(string $title, string $content): array
    {
        $title = ' ' . mb_strtolower($title) . ' ';
        $text = ' ' . mb_strtolower($content) . ' ';
        $scores = [];
        $inTitles = [];
        foreach ($this->phrases as $phrase) {
            $inTitle = preg_match($phrase['pattern'], $title) === 1;
            $inText = preg_match($phrase['pattern'], $text) === 1;
            if (!$inTitle && !$inText) {
                continue;
            }
            // Longer phrases weigh more; matched text is used up so shorter phrases inside it do not count again.
            $weight = substr_count($phrase['phrase'], ' ') + 1;
            $scores[$phrase['module']] = ($scores[$phrase['module']] ?? 0) + $weight * ($inTitle ? 3 : 1);
            $inTitles[$phrase['module']] = ($inTitles[$phrase['module']] ?? false) || $inTitle;
            $title = (string) preg_replace($phrase['pattern'], ' ', $title);
            $text = (string) preg_replace($phrase['pattern'], ' ', $text);
        }
        arsort($scores);
        $best = (float) reset($scores);
        // Words such as "user" or "app" are in most ticket texts: a module only in the text needs twice the score.
        return array_slice(array_filter($scores, function ($score, $module) use ($best, $inTitles) {
            return $score >= ($inTitles[$module] ? 1 : 2) * self::MIN_TEXT_SCORE && $score >= self::MIN_TEXT_SHARE * $best;
        }, ARRAY_FILTER_USE_BOTH), 0, self::MAX_MODULES, true);
    }

    /**
     * The most common modules of the linked tickets.
     *
     * @return array<string, array{source: string, score: float}>
     */
    private function linkModules(string $links): array
    {
        preg_match_all('/\b([A-Z][A-Z0-9_]+-\d+)\b/', $links, $keys);
        if (empty($keys[1])) {
            return [];
        }
        $rows = DB::table('ai_knowledge_modules')->whereIn('jira_key', array_unique($keys[1]))
            ->selectRaw('module_key, COUNT(*) AS n')->groupBy('module_key')->orderByDesc('n')->limit(2)->get();
        $tags = [];
        foreach ($rows as $row) {
            $tags[(string) $row->module_key] = ['source' => 'link', 'score' => (float) $row->n];
        }
        return $tags;
    }

    /**
     * @param array<string, array{source: string, score: float}> $tags
     */
    private function save(string $jiraKey, array $tags): void
    {
        $now = gmdate('Y-m-d H:i:s');
        DB::connection()->transaction(function () use ($jiraKey, $tags, $now) {
            DB::table('ai_knowledge_modules')->where('jira_key', $jiraKey)->where('source', '<>', 'manual')->delete();
            $manual = DB::table('ai_knowledge_modules')->where('jira_key', $jiraKey)->pluck('module_key')->toArray();
            $rows = [];
            foreach ($tags as $module => $tag) {
                if (!in_array($module, $manual, true)) {
                    $rows[] = ['jira_key' => $jiraKey, 'module_key' => $module, 'source' => $tag['source'], 'score' => $tag['score'], 'created_at' => $now];
                }
            }
            if (!empty($rows)) {
                DB::table('ai_knowledge_modules')->insert($rows);
            }
            DB::table('ai_knowledge')->where('jira_key', $jiraKey)->update(['tagged_at' => $now]);
        });
    }
}
