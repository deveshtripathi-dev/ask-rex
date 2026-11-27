<?php

namespace AskRex\Engine;

/**
 * Google Gemini (generateContent REST API) behind the same interface as ClaudeClient.
 *
 * The conversation is stored in the Claude Messages format, so this client converts it to
 * Gemini "contents" on every request and converts the reply back. The model's raw parts are kept
 * in an extra content block ({"type": "gemini_parts", "raw": "<json>"}) and sent back unchanged on
 * the next request, because Gemini requires its thought signatures to be returned as received.
 * Conversations are tied to one provider (ai_conversations.provider), so Claude never sees these blocks.
 *
 * Fallback models: when a model is overloaded (5xx after retries), unavailable (404) or its daily quota is used up,
 * the request moves to the next model of the list and stays there for the rest of the request. Thought signatures
 * are only accepted by the model that made them, so they are replaced when another model continues the conversation.
 *
 * Note: on Google's free tier, prompts and responses may be used to improve Google's products.
 */
class GeminiClient implements ModelClient
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';
    private const MAX_RETRIES = 3;
    private const MAX_RATE_LIMIT_RETRIES = 4;
    /** Total seconds one question may spend waiting for retries, so the request ends before the web server times out. */
    private const MAX_WAIT_SECONDS = 90;
    private const GENERATED_ID_PREFIX = 'gemini_';
    /** https://docs.cloud.google.com/vertex-ai/generative-ai/docs/thought-signatures */
    private const FOREIGN_SIGNATURE = 'skip_thought_signature_validator';

    /** @var string */
    private $apiKey;
    /** @var string[] Main model first, then the fallback models */
    private $models;
    /** @var int */
    private $current = 0;
    /** @var bool Answers must be one JSON value (generationConfig.responseMimeType), see jsonOutput(). */
    private $jsonOutput = false;

    /**
     * A copy that always answers with valid JSON, for calls that parse the answer (QC verification).
     */
    public function jsonOutput(): self
    {
        $client = clone $this;
        $client->jsonOutput = true;
        return $client;
    }
    /** @var int */
    private $waited = 0;

    /**
     * @param string[] $fallbackModels Tried in order when the main model can't answer
     */
    public function __construct(string $apiKey, string $model, array $fallbackModels = [])
    {
        $this->apiKey = $apiKey;
        $this->models = array_values(array_unique(array_merge([$model], $fallbackModels)));
    }

    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object
    {
        $declarations = array_map(function ($tool) {
            return [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'parametersJsonSchema' => $tool['input_schema'],
            ];
        }, $tools);

        $failures = [];
        for (;; $this->current++) {
            $model = $this->models[$this->current];
            $body = [
                'systemInstruction' => ['parts' => array_map(function ($block) {
                    return ['text' => $block['text']];
                }, $system)],
                'contents' => $this->contents($messages, $model),
                'generationConfig' => ['maxOutputTokens' => 16000] + ($this->jsonOutput ? ['responseMimeType' => 'application/json'] : []),
            ];
            // Calls without tools (e.g. QC photo checks) must not send an empty declaration list.
            if (!empty($declarations)) {
                $body['tools'] = [['functionDeclarations' => $declarations]];
                $body['toolConfig'] = ['functionCallingConfig' => ['mode' => $allowTools ? 'AUTO' : 'NONE']];
            }
            try {
                $response = $this->send($model, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                return $this->toMessage($response, $model);
            } catch (ModelUnavailableException $e) {
                // Every model's reason in the final error, so an admin sees why the main model was skipped too.
                $failures[] = $e->getMessage();
                if ($this->current + 1 >= count($this->models)) {
                    throw new AssistantException(implode(' ', $failures), $e->getCode());
                }
            }
        }
    }

    /**
     * One model, with retries for per-minute limits and short outages.
     *
     * @throws ModelUnavailableException when another model should be tried
     * @throws AssistantException for errors another model would not fix
     */
    private function send(string $model, string $json): object
    {
        for ($attempt = 0;; $attempt++) {
            [$status, $responseBody] = $this->post($model, $json);
            $response = json_decode($responseBody);
            if ($status === 200) {
                return $response;
            }
            if ($status === 429 && $this->isDailyQuota($response)) {
                throw new ModelUnavailableException("The daily free quota of Gemini model $model is used up. "
                    . 'Set ai.gemini_model (or ai.gemini_fallback_models) to another model, or try again tomorrow.', 429);
            }
            if ($status === 404) {
                throw new ModelUnavailableException("Gemini model $model is not available.", 404);
            }
            if ($status === 402) {
                // Prepaid billing without credit left. A fallback model can still work (e.g. one with free-tier quota).
                throw new ModelUnavailableException("The Gemini account has no prepaid credit left for model $model. "
                    . 'Top up the credits in Google AI Studio (Billing), or set another API key.', 402);
            }
            // Per-minute limits (the free tier allows only a few requests per minute): wait as long as Google asks.
            $maxRetries = $status === 429 ? self::MAX_RATE_LIMIT_RETRIES : self::MAX_RETRIES;
            $retryable = $status === 0 || $status === 429 || $status >= 500;
            if (!$retryable) {
                throw new AssistantException("Gemini API error ($status): " . ($response->error->message ?? 'HTTP ' . $status), $status);
            }
            $message = $status === 429
                ? 'The Gemini free tier rate limit was reached. Please wait a minute and try again.'
                : "Gemini model $model is overloaded or unreachable right now. Please try again later.";
            $hasFallback = $this->current + 1 < count($this->models);
            if ($attempt >= $maxRetries || ($status === 429 && $hasFallback)) {
                // A fallback model has its own per-minute limit, so switching beats waiting.
                throw new ModelUnavailableException("Gemini API error ($status): $message", $status);
            }
            $delay = $this->retryDelay($response);
            $sleep = min(60, $delay > 0 ? $delay + 1 : 2 ** ($attempt + 1));
            if ($this->waited + $sleep > self::MAX_WAIT_SECONDS) {
                throw new AssistantException("Gemini API error ($status): $message", $status);
            }
            $this->waited += $sleep;
            sleep($sleep);
        }
    }

    /**
     * Whether a 429 is a per-day quota (retrying today won't help) rather than a per-minute one.
     */
    private function isDailyQuota(?object $response): bool
    {
        foreach ($response->error->details ?? [] as $detail) {
            foreach ($detail->violations ?? [] as $violation) {
                if (stripos($violation->quotaId ?? '', 'PerDay') !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Claude-format messages => Gemini contents (consecutive turns of the same role are merged).
     */
    private function contents(array $messages, string $model): array
    {
        $toolNames = [];
        $contents = [];
        foreach ($messages as $message) {
            $role = $message['role'] === 'assistant' ? 'model' : 'user';
            $blocks = json_decode(json_encode($message['content']), true);
            $parts = [];
            foreach ($blocks as $block) {
                if ($block['type'] === 'tool_use') {
                    $toolNames[$block['id']] = $block['name'];
                }
            }
            foreach ($blocks as $block) {
                if ($block['type'] === 'gemini_parts') {
                    // The model's own parts, unchanged (decoded as objects so {} stays an object).
                    $parts = json_decode($block['raw']);
                    if (isset($block['model']) && $block['model'] !== $model) {
                        // Another model wrote these parts; its thought signatures are not valid for this model.
                        // Gemini 3 rejects function calls without a signature, so those get Google's documented
                        // placeholder (a last resort that may lower quality a little; only used after a fallback).
                        /** @var \stdClass $part */
                        foreach ($parts as $part) {
                            unset($part->thoughtSignature);
                            if (isset($part->functionCall)) {
                                $part->thoughtSignature = self::FOREIGN_SIGNATURE;
                            }
                        }
                    }
                    break;
                }
                $part = $this->toPart($block, $toolNames);
                if ($part !== null) {
                    $parts[] = $part;
                }
            }
            if (empty($parts) && $role === 'model') {
                // A model turn that ended without parts (the answer was written in an earlier turn). Dropping it would
                // put the next question right after a function response, and Gemini then answers with nothing.
                $parts = [['text' => '(answered above)']];
            }
            if (empty($parts)) {
                continue;
            }
            $last = count($contents) - 1;
            if ($last >= 0 && $contents[$last]['role'] === $role) {
                $contents[$last]['parts'] = array_merge($contents[$last]['parts'], $parts);
            } else {
                $contents[] = ['role' => $role, 'parts' => $parts];
            }
        }
        return $contents;
    }

    /**
     * One Claude content block => one Gemini part (null for blocks Gemini doesn't need).
     */
    private function toPart(array $block, array $toolNames): ?array
    {
        switch ($block['type']) {
            case 'text':
                return ['text' => $block['text']];
            case 'image':
            case 'document':
                // Claude image or PDF block (base64 source) => Gemini inline data.
                return ['inlineData' => ['mimeType' => $block['source']['media_type'], 'data' => $block['source']['data']]];
            case 'tool_use':
                return ['functionCall' => ['name' => $block['name'], 'args' => (object) $block['input']]];
            case 'tool_result':
                $response = [
                    'name' => $toolNames[$block['tool_use_id']] ?? 'unknown',
                    'response' => [!empty($block['is_error']) ? 'error' : 'result' => $block['content']],
                ];
                if (strpos($block['tool_use_id'], self::GENERATED_ID_PREFIX) !== 0) {
                    $response['id'] = $block['tool_use_id'];
                }
                return ['functionResponse' => $response];
        }
        return null;
    }

    /**
     * Gemini response => Claude-format message object (content, stop_reason, usage).
     */
    private function toMessage(object $response, string $model): object
    {
        $candidate = $response->candidates[0] ?? null;
        $parts = $candidate->content->parts ?? [];
        $content = [(object) ['type' => 'gemini_parts', 'model' => $model, 'raw' => json_encode($parts, JSON_UNESCAPED_UNICODE)]];
        $hasCall = false;
        foreach ($parts as $part) {
            if (isset($part->functionCall)) {
                $hasCall = true;
                $content[] = (object) [
                    'type' => 'tool_use',
                    'id' => $part->functionCall->id ?? self::GENERATED_ID_PREFIX . bin2hex(random_bytes(8)),
                    'name' => $part->functionCall->name,
                    'input' => $part->functionCall->args ?? new \stdClass(),
                ];
            } elseif (isset($part->text) && empty($part->thought)) {
                $content[] = (object) ['type' => 'text', 'text' => $part->text];
            }
        }

        $finish = $candidate->finishReason ?? 'BLOCKED';
        if ($hasCall) {
            $stopReason = 'tool_use';
        } elseif ($finish === 'STOP') {
            $stopReason = 'end_turn';
        } elseif ($finish === 'MAX_TOKENS') {
            $stopReason = 'max_tokens';
        } elseif ($finish === 'MALFORMED_FUNCTION_CALL') {
            $stopReason = 'end_turn';
            // Gemini says what it tried to call; logged to find tool schemas it struggles with.
            \AskRex\Support\Log::write(
                'assistant-errors.txt',
                '[' . date('Y-m-d H:i:s') . '] Gemini malformed function call: ' . mb_substr((string) ($candidate->finishMessage ?? ''), 0, 2000)
            );
            $content[] = (object) ['type' => 'text', 'text' => 'Sorry, I could not work out how to look that up. Please rephrase the question.'];
        } else {
            $stopReason = 'refusal';
        }

        $usage = $response->usageMetadata ?? new \stdClass();
        $cached = (int) ($usage->cachedContentTokenCount ?? 0);
        return (object) [
            'content' => $content,
            'stop_reason' => $stopReason,
            'model' => $model,
            'usage' => (object) [
                'input_tokens' => (int) ($usage->promptTokenCount ?? 0) - $cached,
                'output_tokens' => (int) ($usage->candidatesTokenCount ?? 0) + (int) ($usage->thoughtsTokenCount ?? 0),
                'cache_read_input_tokens' => $cached,
            ],
        ];
    }

    /**
     * Seconds from a google.rpc.RetryInfo detail ("retryDelay": "23s"), or 0.
     */
    private function retryDelay(?object $response): int
    {
        foreach ($response->error->details ?? [] as $detail) {
            if (isset($detail->retryDelay)) {
                return (int) ceil((float) rtrim($detail->retryDelay, 's'));
            }
        }
        return 0;
    }

    /**
     * @return array{0: int, 1: string} HTTP status (0 on network error) and body
     */
    private function post(string $model, string $json): array
    {
        $curl = curl_init(sprintf(self::URL, rawurlencode($model)));
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-goog-api-key: ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
        ]);
        $body = curl_exec($curl);
        $status = $body === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return [$status, (string) $body];
    }
}
