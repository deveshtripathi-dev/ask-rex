<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Keeps ai_knowledge_chunks in step with ai_knowledge: each ticket is cut into parts of about CHUNK_CHARS characters
 * (on paragraph boundaries) and every part gets an embedding. Only tickets whose text, or the embedding model,
 * changed since the last run are embedded again, so the nightly run is short after the first one.
 */
class KnowledgeIndex
{
    public const CHUNK_CHARS = 1200;
    /** Chunks sent to the embedding model per call. */
    private const BATCH = 16;

    private EmbeddingClient $embeddings;

    public function __construct(EmbeddingClient $embeddings)
    {
        $this->embeddings = $embeddings;
    }

    /**
     * @param callable(string): void $progress gets a line after every batch
     * @return array{embedded: int, chunks: int, removed: int, unchanged: int}
     */
    public function run(int $limit, callable $progress): array
    {
        $removed = $this->removeStale();
        $stored = [];
        foreach (DB::table('ai_knowledge_chunks')->where('chunk_no', 0)->get(['jira_key', 'content_hash']) as $row) {
            $stored[$row->jira_key] = $row->content_hash;
        }
        $pending = [];
        $unchanged = 0;
        $embedded = 0;
        $chunks = 0;
        $tickets = DB::table('ai_knowledge')->where('hidden', 0)->orderByDesc('jira_updated_at')->cursor();
        foreach ($tickets as $ticket) {
            $hash = $this->hash($ticket);
            if (($stored[$ticket->jira_key] ?? '') === $hash) {
                $unchanged++;
                continue;
            }
            $pending[] = ['ticket' => $ticket, 'hash' => $hash];
            if (count($pending) >= self::BATCH) {
                $chunks += $this->embedTickets($pending);
                $embedded += count($pending);
                $pending = [];
                $progress("$embedded tickets embedded ($chunks chunks)");
            }
            if ($limit > 0 && $embedded + count($pending) >= $limit) {
                break;
            }
        }
        if (!empty($pending)) {
            $chunks += $this->embedTickets($pending);
            $embedded += count($pending);
        }
        return ['embedded' => $embedded, 'chunks' => $chunks, 'removed' => $removed, 'unchanged' => $unchanged];
    }

    /**
     * Cuts a ticket's text into parts; the first starts with the title, so a short ticket is one part.
     *
     * @return string[]
     */
    public static function chunks(string $title, string $content): array
    {
        $parts = [];
        $current = $title;
        foreach (preg_split('/\n\s*\n/', $content) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/[ \t]+/', ' ', $paragraph));
            if ($paragraph === '') {
                continue;
            }
            foreach (self::split($paragraph) as $piece) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 2 > self::CHUNK_CHARS) {
                    $parts[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $piece : $current . "\n\n" . $piece;
            }
        }
        if ($current !== '') {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * A paragraph longer than a chunk, cut at spaces.
     *
     * @return string[]
     */
    private static function split(string $paragraph): array
    {
        $pieces = [];
        while (mb_strlen($paragraph) > self::CHUNK_CHARS) {
            $cut = mb_strrpos(mb_substr($paragraph, 0, self::CHUNK_CHARS), ' ') ?: self::CHUNK_CHARS;
            $pieces[] = trim(mb_substr($paragraph, 0, $cut));
            $paragraph = trim(mb_substr($paragraph, $cut));
        }
        $pieces[] = $paragraph;
        return $pieces;
    }

    /**
     * @param array<int, array{ticket: object, hash: string}> $pending
     * @return int chunks stored
     */
    private function embedTickets(array $pending): int
    {
        $documents = [];
        foreach ($pending as $index => $item) {
            foreach (self::chunks((string) $item['ticket']->title, (string) $item['ticket']->content) as $number => $text) {
                $documents["$index:$number"] = ['title' => $item['ticket']->jira_key . ' ' . $item['ticket']->title, 'text' => $text];
            }
        }
        $vectors = [];
        foreach (array_chunk($documents, self::BATCH, true) as $batch) {
            $vectors += $this->embeddings->embedDocuments($batch);
        }
        $now = gmdate('Y-m-d H:i:s');
        DB::connection()->transaction(function () use ($pending, $documents, $vectors, $now) {
            foreach ($pending as $item) {
                DB::table('ai_knowledge_chunks')->where('jira_key', $item['ticket']->jira_key)->delete();
            }
            $rows = [];
            foreach ($documents as $id => $document) {
                [$index, $number] = array_map('intval', explode(':', (string) $id));
                $rows[] = ['jira_key' => $pending[$index]['ticket']->jira_key, 'chunk_no' => $number, 'text' => $document['text'],
                    'model' => $this->embeddings->model(), 'dimensions' => $this->embeddings->dimensions(),
                    'embedding' => Vectors::pack($vectors[$id]), 'content_hash' => $pending[$index]['hash'], 'created_at' => $now];
            }
            DB::table('ai_knowledge_chunks')->insert($rows);
        });
        return count($documents);
    }

    /** Chunks of tickets that were removed or hidden. */
    private function removeStale(): int
    {
        return DB::table('ai_knowledge_chunks')->whereNotIn('jira_key', function ($query) {
            $query->select('jira_key')->from('ai_knowledge')->where('hidden', 0);
        })->delete();
    }

    private function hash(object $ticket): string
    {
        return sha1($this->embeddings->model() . '|' . $this->embeddings->dimensions() . '|' . self::CHUNK_CHARS . '|'
            . $ticket->jira_key . '|' . $ticket->title . '|' . $ticket->content);
    }
}
