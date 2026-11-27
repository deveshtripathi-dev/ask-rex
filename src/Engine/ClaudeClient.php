<?php

namespace AskRex\Engine;

/**
 * Minimal client for the Anthropic Messages API.
 *
 * Raw curl because the official PHP SDK requires PHP 8.1+ and this app runs on PHP 7.4.
 * Responses are decoded as objects (not arrays) so assistant content blocks, including
 * thinking blocks and empty tool inputs ({}), can be sent back to the API unchanged.
 */
class ClaudeClient implements ModelClient
{
    private const URL = 'https://api.anthropic.com/v1/messages';
    private const MAX_RETRIES = 2;
    /** Models that accept fallbacks: "default" (server-side fallback when a request is refused). */
    private const FALLBACK_MODELS = ['claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    /** @var string */
    private $apiKey;
    /** @var string */
    private $model;
    /** @var string */
    private $effort;

    public function __construct(string $apiKey, string $model, string $effort)
    {
        $this->apiKey = $apiKey;
        $this->model = $model;
        $this->effort = $effort;
    }

    /**
     * @param array $system   System content blocks
     * @param array $tools    Tool definitions
     * @param array $messages Conversation, oldest first
     * @param bool  $allowTools false forces a final text answer (tool_choice none)
     * @return object Decoded Message response
     */
    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object
    {
        $body = [
            'model' => $this->model,
            'max_tokens' => 16000,
            'system' => $system,
            'tools' => $tools,
            'messages' => $messages,
            'output_config' => ['effort' => $this->effort],
            // Caches the growing conversation; the system prompt has its own breakpoint.
            'cache_control' => ['type' => 'ephemeral'],
        ];
        if (empty($tools)) {
            // A chat without tools (e.g. the field app's help-only set) sends neither tools nor tool_choice.
            unset($body['tools']);
        } elseif (!$allowTools) {
            $body['tool_choice'] = ['type' => 'none'];
        }
        $headers = [
            'content-type: application/json',
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: 2023-06-01',
        ];
        if (in_array($this->model, self::FALLBACK_MODELS, true)) {
            $body['fallbacks'] = 'default';
            $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01';
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        for ($attempt = 0;; $attempt++) {
            [$status, $responseBody, $retryAfter] = $this->post($json, $headers);
            if ($status === 200) {
                return json_decode($responseBody);
            }
            $retryable = $status === 0 || $status === 429 || $status >= 500;
            if (!$retryable || $attempt >= self::MAX_RETRIES) {
                $error = json_decode($responseBody);
                $message = $error->error->message ?? ('HTTP ' . $status);
                throw new AssistantException("Claude API error ($status): $message", $status);
            }
            sleep(min(10, max(1, $retryAfter ?: 2 ** $attempt)));
        }
    }

    /**
     * @return array{0: int, 1: string, 2: int} HTTP status (0 on network error), body, retry-after seconds
     */
    private function post(string $json, array $headers): array
    {
        $retryAfter = 0;
        $curl = curl_init(self::URL);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$retryAfter) {
                if (stripos($header, 'retry-after:') === 0) {
                    $retryAfter = (int) trim(substr($header, 12));
                }
                return strlen($header);
            },
        ]);
        $body = curl_exec($curl);
        $status = $body === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return [$status, (string) $body, $retryAfter];
    }
}
