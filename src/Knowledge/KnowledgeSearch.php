<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Hybrid search of the knowledge base: the full-text search REX uses today (title counts double, older tickets lower)
 * plus a search on meaning (cosine similarity of the question's embedding with every ticket chunk, computed here in
 * PHP). Both lists are merged by reciprocal rank fusion, so a ticket found by both comes first, and a ticket that uses
 * other words than the question (e.g. "store info" for "location meta") is still found.
 */
class KnowledgeSearch
{
    /** Candidates taken from each list before merging. */
    private const CANDIDATES = 30;
    /** Reciprocal rank fusion constant (the usual 60). */
    private const RRF_K = 60;
    private const MODULES = '(SELECT GROUP_CONCAT(m.module_key ORDER BY m.score DESC) FROM ai_knowledge_modules m WHERE m.jira_key = ai_knowledge.jira_key) AS modules';

    private KnowledgeSettings $settings;
    private ?EmbeddingClient $embeddings;

    public function __construct(KnowledgeSettings $settings, ?EmbeddingClient $embeddings)
    {
        $this->settings = $settings;
        $this->embeddings = $embeddings;
    }

    /**
     * @param string $mode hybrid, keyword or vector (keyword and vector for comparing)
     * @return array<int, array<string, mixed>> ai_knowledge rows with modules, found_by and excerpt_text, best first
     */
    public function search(string $query, ?string $kind, ?string $module, bool $includeOld, int $limit, string $mode = 'hybrid'): array
    {
        [$where, $params] = $this->filters($kind, $includeOld, $module);
        $keyword = $mode === 'vector' ? [] : $this->keyword($query, $where, $params);
        $meaning = $mode === 'keyword' ? [] : $this->meaning($query, $where, $params);
        $scores = [];
        $foundBy = [];
        $weights = ['keyword' => $this->settings->keywordWeight(), 'meaning' => 1.0];
        foreach (['keyword' => array_keys($keyword), 'meaning' => array_keys($meaning)] as $list => $keys) {
            foreach ($keys as $rank => $key) {
                $scores[$key] = ($scores[$key] ?? 0) + $weights[$list] / (self::RRF_K + $rank + 1);
                $foundBy[$key][] = $list;
            }
        }
        arsort($scores);
        $keys = array_slice(array_keys($scores), 0, $limit);
        if (empty($keys)) {
            return [];
        }
        $rows = [];
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        foreach (
            DB::connection()->select('SELECT jira_key, title, kind, status, jira_updated_at, newer_related, content, ' . self::MODULES
            . " FROM ai_knowledge WHERE jira_key IN ($placeholders)", $keys) as $row
        ) {
            $rows[$row->jira_key] = (array) $row;
        }
        $result = [];
        foreach ($keys as $key) {
            if (isset($rows[$key])) {
                $result[] = $rows[$key] + ['found_by' => implode('+', $foundBy[$key]), 'best_chunk' => $meaning[$key]['text'] ?? null,
                    'similarity' => isset($meaning[$key]) ? round($meaning[$key]['similarity'], 3) : null];
            }
        }
        return $result;
    }

    /**
     * Search filters: not hidden, built (resolution), not older than max_age_years unless $includeOld, kind, module.
     *
     * @return array{0: string, 1: array<int, mixed>} SQL condition on ai_knowledge and its parameters
     */
    private function filters(?string $kind, bool $includeOld, ?string $module): array
    {
        $resolutions = $this->settings->resolutions();
        $where = ['ai_knowledge.hidden = 0', '(ai_knowledge.resolution IS NULL OR ai_knowledge.resolution IN ('
            . implode(', ', array_fill(0, count($resolutions), '?')) . '))'];
        $params = $resolutions;
        if (!$includeOld) {
            $where[] = 'ai_knowledge.jira_updated_at >= UTC_TIMESTAMP() - INTERVAL ' . $this->settings->maxAgeYears() . ' YEAR';
        }
        if ($kind !== null) {
            $where[] = 'ai_knowledge.kind = ?';
            $params[] = $kind;
        }
        if ($module !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM ai_knowledge_modules km WHERE km.jira_key = ai_knowledge.jira_key AND km.module_key = ?)';
            $params[] = $module;
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Full-text match as in REX: a title match counts double, lowered by 15% per year since the ticket last changed.
     * Words of 1-2 letters (QC, BA) are not in the full-text index: then every word must occur (LIKE), newest first.
     *
     * @param array<int, mixed> $params
     * @return array<string, true> jira keys, best first
     */
    private function keyword(string $query, string $where, array $params): array
    {
        $rows = DB::connection()->select(
            'SELECT jira_key, (2 * MATCH(title) AGAINST (? IN NATURAL LANGUAGE MODE) + MATCH(title, keywords, content) AGAINST (? IN NATURAL LANGUAGE MODE))
                / (1 + 0.15 * GREATEST(0, TIMESTAMPDIFF(DAY, jira_updated_at, UTC_TIMESTAMP())) / 365) AS score
             FROM ai_knowledge WHERE ' . $where . ' AND MATCH(title, keywords, content) AGAINST (? IN NATURAL LANGUAGE MODE)
             ORDER BY score DESC, jira_updated_at DESC LIMIT ' . self::CANDIDATES,
            array_merge([$query, $query], $params, [$query])
        );
        if (empty($rows)) {
            $words = array_slice(array_values(array_filter(preg_split('/\s+/', $query) ?: [], function ($word) {
                return mb_strlen($word) >= 2;
            })), 0, 5);
            if (empty($words)) {
                return [];
            }
            $like = [];
            foreach ($words as $word) {
                $like[] = "CONCAT_WS(' ', title, keywords, content) LIKE ?";
                $params[] = '%' . addcslashes($word, '%_\\') . '%';
            }
            $rows = DB::connection()->select('SELECT jira_key FROM ai_knowledge WHERE ' . $where . ' AND ' . implode(' AND ', $like)
                . ' ORDER BY jira_updated_at DESC LIMIT ' . self::CANDIDATES, $params);
        }
        return array_fill_keys(array_column(array_map('get_object_vars', $rows), 'jira_key'), true);
    }

    /**
     * Tickets whose best chunk is closest in meaning to the query, at least min_similarity, lowered by age like the
     * keyword search. Empty when no embedding model is set or it does not answer (the keyword half still works).
     *
     * @param array<int, mixed> $params
     * @return array<string, array{similarity: float, text: string}> jira key => best chunk, best first
     */
    private function meaning(string $query, string $where, array $params): array
    {
        if ($this->embeddings === null) {
            return [];
        }
        try {
            $vector = $this->embeddings->embedQuery($query);
        } catch (\RuntimeException $e) {
            \AskRex\Support\Log::write('ask-rex-errors.txt', '[' . gmdate('Y-m-d H:i:s') . '] knowledge search without meaning: ' . $e->getMessage());
            return [];
        }
        $rows = DB::connection()->select(
            'SELECT c.jira_key, c.text, c.embedding, TIMESTAMPDIFF(DAY, ai_knowledge.jira_updated_at, UTC_TIMESTAMP()) AS age_days
             FROM ai_knowledge_chunks c JOIN ai_knowledge ON ai_knowledge.jira_key = c.jira_key
             WHERE c.model = ? AND c.dimensions = ? AND ' . $where,
            array_merge([$this->embeddings->model(), count($vector)], $params)
        );
        $best = [];
        $minimum = $this->settings->minSimilarity();
        foreach ($rows as $row) {
            $similarity = Vectors::dot($vector, Vectors::unpack($row->embedding));
            if ($similarity >= $minimum && $similarity > ($best[$row->jira_key]['similarity'] ?? -1)) {
                $best[$row->jira_key] = ['similarity' => $similarity, 'text' => (string) $row->text,
                    'rank' => $similarity / (1 + 0.15 * max(0, (int) $row->age_days) / 365)];
            }
        }
        uasort($best, function ($a, $b) {
            return $b['rank'] <=> $a['rank'];
        });
        return array_slice($best, 0, self::CANDIDATES, true);
    }
}
