<?php

namespace AskRex\Engine;

/**
 * Our own model (e.g. Gemma 4) served by Ollama (/api/chat), behind the same interface as ClaudeClient.
 *
 * The conversation is stored in the Claude Messages format, so this client converts it to Ollama messages on every
 * request and converts the reply back. Ollama's tool calls have no ids, so ids are generated here and the tool results
 * are matched back by tool name. The model is reported as "ollama/<model>", so stored usage shows provider "ollama"
 * (no list price: cost stays empty).
 *
 * Nothing leaves our own infrastructure: the Ollama server runs on our hardware (ai.ollama_url).
 */
class OllamaClient implements ModelClient
{
    private const GENERATED_ID_PREFIX = 'ollama_';

    private string $url;
    private string $model;
    private bool $think;
    private int $contextTokens;
    private int $timeout;

    /**
     * @param string $url Ollama server, e.g. http://127.0.0.1:11434
     * @param bool $think Let the model reason before answering (better tool choice, much slower on a CPU)
     * @param int $contextTokens Context window (num_ctx); the system prompt and tools alone need several thousand
     * @param int $timeout Seconds one model call may take
     */
    public function __construct(string $url, string $model, bool $think = false, int $contextTokens = 32768, int $timeout = 600)
    {
        $this->url = rtrim($url, '/');
        $this->model = $model;
        $this->think = $think;
        $this->contextTokens = $contextTokens;
        $this->timeout = $timeout;
    }

    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object
    {
        $body = [
            'model' => $this->model,
            'messages' => array_merge([['role' => 'system', 'content' => implode("\n\n", array_map(function ($block) {
                return (string) $block['text'];
            }, $system))]], $this->messages($messages)),
            'stream' => false,
            'think' => $this->think,
            'options' => ['num_ctx' => $this->contextTokens, 'temperature' => 0.2],
        ];
        // Ollama has no tool_choice: a forced final answer simply sends no tools.
        if (!empty($tools) && $allowTools) {
            $body['tools'] = array_map(function ($tool) {
                return ['type' => 'function', 'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => $tool['input_schema'],
                ]];
            }, $tools);
        }
        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        [$status, $responseBody] = $this->post($json);
        $response = json_decode($responseBody);
        if ($status !== 200 || !is_object($response)) {
            $error = is_object($response) ? (string) ($response->error ?? '') : '';
            throw new AssistantException(
                $status === 0
                    ? "Our own AI model ($this->model) is not reachable at $this->url. Please try again later."
                    : "Ollama error ($status): " . ($error ?: 'no valid answer'),
                $status === 0 ? 503 : 502
            );
        }
        return $this->toMessage($response);
    }

    /**
     * Claude-format messages => Ollama messages (tool results become role "tool" messages).
     *
     * @return array<int, array<string, mixed>>
     */
    private function messages(array $messages): array
    {
        $toolNames = [];
        $result = [];
        foreach ($messages as $message) {
            $blocks = json_decode((string) json_encode($message['content']), true);
            if (is_string($blocks)) {
                $blocks = [['type' => 'text', 'text' => $blocks]];
            }
            $text = [];
            $images = [];
            $calls = [];
            foreach ((array) $blocks as $block) {
                switch ($block['type'] ?? '') {
                    case 'text':
                        $text[] = (string) $block['text'];
                        break;
                    case 'image':
                        $images[] = (string) $block['source']['data'];
                        break;
                    case 'tool_use':
                        $toolNames[$block['id']] = $block['name'];
                        $arguments = (object) ($block['input'] ?? []);
                        $calls[] = ['function' => ['name' => $block['name'], 'arguments' => $arguments]];
                        break;
                    case 'tool_result':
                        $content = is_string($block['content']) ? $block['content'] : (string) json_encode($block['content']);
                        $result[] = [
                            'role' => 'tool',
                            'tool_name' => $toolNames[$block['tool_use_id']] ?? 'unknown',
                            'content' => (!empty($block['is_error']) ? 'Error: ' : '') . $content,
                        ];
                        break;
                }
            }
            if ($message['role'] === 'assistant') {
                $entry = ['role' => 'assistant', 'content' => implode("\n", $text)];
                if (!empty($calls)) {
                    $entry['tool_calls'] = $calls;
                }
                $result[] = $entry;
            } elseif (!empty($text) || !empty($images)) {
                $entry = ['role' => 'user', 'content' => implode("\n", $text)];
                if (!empty($images)) {
                    $entry['images'] = $images;
                }
                $result[] = $entry;
            }
        }
        return $result;
    }

    /**
     * Ollama response => Claude-format message object (content, stop_reason, usage).
     */
    private function toMessage(object $response): object
    {
        $message = $response->message ?? new \stdClass();
        $content = [];
        $text = trim((string) ($message->content ?? ''));
        if ($text !== '') {
            $content[] = (object) ['type' => 'text', 'text' => $text];
        }
        foreach ($message->tool_calls ?? [] as $call) {
            $arguments = $call->function->arguments ?? new \stdClass();
            if (is_string($arguments)) {
                $arguments = json_decode($arguments) ?: new \stdClass();
            }
            $content[] = (object) [
                'type' => 'tool_use',
                'id' => self::GENERATED_ID_PREFIX . bin2hex(random_bytes(8)),
                'name' => (string) ($call->function->name ?? ''),
                'input' => $arguments,
            ];
        }
        $hasCall = !empty($message->tool_calls);
        $done = (string) ($response->done_reason ?? 'stop');
        return (object) [
            'content' => $content,
            'stop_reason' => $hasCall ? 'tool_use' : ($done === 'length' ? 'max_tokens' : 'end_turn'),
            'model' => 'ollama/' . $this->model,
            'usage' => (object) [
                'input_tokens' => (int) ($response->prompt_eval_count ?? 0),
                'output_tokens' => (int) ($response->eval_count ?? 0),
            ],
        ];
    }

    /**
     * @return array{0: int, 1: string} HTTP status (0 on network error) and body
     */
    private function post(string $json): array
    {
        $curl = curl_init($this->url . '/api/chat');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['content-type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
        ]);
        $body = curl_exec($curl);
        $status = $body === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return [$status, (string) $body];
    }
}
