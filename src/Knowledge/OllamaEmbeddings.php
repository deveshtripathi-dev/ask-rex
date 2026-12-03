<?php

namespace AskRex\Knowledge;

/**
 * Embeddings from a model on Ollama (/api/embed), by default EmbeddingGemma: multilingual, runs on a CPU, and its
 * vectors can be shortened (Matryoshka) to 256 numbers with little loss, which keeps the search in PHP fast.
 */
class OllamaEmbeddings implements EmbeddingClient
{
    private string $url;
    private string $model;
    private int $dimensions;
    private int $timeout;

    public function __construct(string $url, string $model, int $dimensions = 256, int $timeout = 600)
    {
        $this->url = rtrim($url, '/');
        $this->model = $model;
        $this->dimensions = $dimensions;
        $this->timeout = $timeout;
    }

    public function model(): string
    {
        return 'ollama/' . $this->model;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    public function embedDocuments(array $documents): array
    {
        $inputs = array_map(function (array $document) {
            return $this->isGemma()
                ? 'title: ' . ($document['title'] !== '' ? $document['title'] : 'none') . ' | text: ' . $document['text']
                : $document['title'] . "\n" . $document['text'];
        }, $documents);
        return array_combine(array_keys($documents), $this->embed(array_values($inputs)));
    }

    public function embedQuery(string $query): array
    {
        return $this->embed([$this->isGemma() ? 'task: search result | query: ' . $query : $query])[0];
    }

    /** EmbeddingGemma was trained with task prompts; other models get the plain text. */
    private function isGemma(): bool
    {
        return stripos($this->model, 'embeddinggemma') === 0;
    }

    /**
     * @param string[] $inputs
     * @return array<int, float[]>
     */
    private function embed(array $inputs): array
    {
        $curl = curl_init($this->url . '/api/embed');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['model' => $this->model, 'input' => $inputs, 'dimensions' => $this->dimensions,
                'truncate' => true], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $data = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !isset($data['embeddings']) || count($data['embeddings']) !== count($inputs)) {
            throw new \RuntimeException('Embedding model did not answer (HTTP ' . $status . '): ' . mb_substr((string) ($data['error'] ?? $body), 0, 200));
        }
        return array_map([Vectors::class, 'normalise'], $data['embeddings']);
    }
}
