<?php

namespace AskRex\Knowledge;

/**
 * Turns text into vectors for the knowledge search. Documents (ticket chunks) and questions may be embedded
 * differently (task prompts), so they have separate methods. Vectors come back normalised to length 1, so the cosine
 * similarity of two vectors is their dot product.
 */
interface EmbeddingClient
{
    /** Model name stored with every chunk; chunks of another model are not compared with this model's queries. */
    public function model(): string;

    public function dimensions(): int;

    /**
     * @param array<array-key, array{title: string, text: string}> $documents
     * @return array<array-key, float[]> one vector per document, same keys
     */
    public function embedDocuments(array $documents): array;

    /** @return float[] */
    public function embedQuery(string $query): array;
}
