<?php

namespace AskRex\Engine;

/**
 * Our own model served by any OpenAI-compatible server (/v1/chat/completions): vLLM on our GPU server, or Ollama's
 * OpenAI endpoint for local tests. Provider "own" (ai.own_url, ai.own_model), behind the same interface as ClaudeClient.
 *
 * The conversation is stored in the Claude Messages format, so it is converted to chat-completion messages on every
 * request and the reply is converted back; tool calls keep the server's ids. The model is reported as "own/<model>",
 * so stored usage shows provider "own" (no list price: cost stays empty).
 */
class OpenAiCompatibleClient implements ModelClient
{
    private string $url;
    private string $model;
    private string $apiKey;
    private int $timeout;

    /**
     * @param string $url Base URL including /v1, e.g. http://gpu-1:8000/v1
     * @param string $apiKey Sent as a bearer token when set (vLLM --api-key)
     * @param int $timeout Seconds one model call may take
     */
    public function __construct(string $url, string $model, string $apiKey = '', int $timeout = 600)
    {
        $this->url = rtrim($url, '/');
        $this->model = $model;
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
    }

    public function createMessage(array $system, array $tools, array $messages, bool $allowTools = true): object
    {
        $body = [
            'model' => $this->model,
            'messages' => array_merge([['role' => 'system', 'content' => implode("\n\n", array_map(function ($block) {
                return (string) $block['text'];
            }, $system))]], $this->messages($messages)),
            'temperature' => 0.2,
        ];
        // A forced final answer sends no tools (not every server supports tool_choice "none").
        if (!empty($tools) && $allowTools) {
            $body['tools'] = array_map(function ($tool) {
                return ['type' => 'function', 'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => $tool['input_schema'],
                ]];
            }, $tools);
        }
        [$status, $responseBody] = $this->post((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $response = json_decode($responseBody);
        if ($status === 0 || $status === 429 || $status >= 500) {
            // Not reachable, overloaded or down: the router may try the next provider.
            throw new ModelUnavailableException("Our own AI model ($this->model) is not available (HTTP $status).", $status ?: 503);
        }
        if ($status !== 200 || !is_object($response) || empty($response->choices)) {
            $error = is_object($response) ? (string) ($response->error->message ?? $response->error ?? '') : '';
            throw new AssistantException("Own model error ($status): " . ($error ?: 'no valid answer'), 502);
        }
        return $this->toMessage($response);
    }

    /**
     * Claude-format messages => chat-completion messages (tool results become role "tool" messages).
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function messages(array $messages): array
    {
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
                        $images[] = 'data:' . $block['source']['media_type'] . ';base64,' . $block['source']['data'];
                        break;
                    case 'tool_use':
                        $calls[] = ['id' => (string) $block['id'], 'type' => 'function', 'function' => [
                            'name' => (string) $block['name'],
                            'arguments' => (string) json_encode((object) ($block['input'] ?? [])),
                        ]];
                        break;
                    case 'tool_result':
                        $content = is_string($block['content']) ? $block['content'] : (string) json_encode($block['content']);
                        $result[] = ['role' => 'tool', 'tool_call_id' => (string) $block['tool_use_id'],
                            'content' => (!empty($block['is_error']) ? 'Error: ' : '') . $content];
                        break;
                }
            }
            if ($message['role'] === 'assistant') {
                $entry = ['role' => 'assistant', 'content' => implode("\n", $text)];
                if (!empty($calls)) {
                    $entry['tool_calls'] = $calls;
                }
                $result[] = $entry;
            } elseif (!empty($images)) {
                $parts = [['type' => 'text', 'text' => implode("\n", $text)]];
                foreach ($images as $url) {
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                }
                $result[] = ['role' => 'user', 'content' => $parts];
            } elseif (!empty($text)) {
                $result[] = ['role' => 'user', 'content' => implode("\n", $text)];
            }
        }
        return $result;
    }

    /**
     * Chat-completion response => Claude-format message object (content, stop_reason, usage).
     */
    private function toMessage(object $response): object
    {
        $choice = $response->choices[0];
        $message = $choice->message ?? new \stdClass();
        $content = [];
        $text = trim((string) ($message->content ?? ''));
        if ($text !== '') {
            $content[] = (object) ['type' => 'text', 'text' => $text];
        }
        foreach ($message->tool_calls ?? [] as $call) {
            $arguments = $call->function->arguments ?? '{}';
            $arguments = is_string($arguments) ? (json_decode($arguments) ?: new \stdClass()) : (object) $arguments;
            $content[] = (object) [
                'type' => 'tool_use',
                'id' => (string) ($call->id ?? 'own_' . bin2hex(random_bytes(8))),
                'name' => (string) ($call->function->name ?? ''),
                'input' => $arguments,
            ];
        }
        $finish = (string) ($choice->finish_reason ?? 'stop');
        return (object) [
            'content' => $content,
            'stop_reason' => !empty($message->tool_calls) ? 'tool_use' : ($finish === 'length' ? 'max_tokens' : 'end_turn'),
            'model' => 'own/' . $this->model,
            'usage' => (object) [
                'input_tokens' => (int) ($response->usage->prompt_tokens ?? 0),
                'output_tokens' => (int) ($response->usage->completion_tokens ?? 0),
            ],
        ];
    }

    /**
     * @return array{0: int, 1: string} HTTP status (0 on network error) and body
     */
    private function post(string $json): array
    {
        $headers = ['content-type: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'authorization: Bearer ' . $this->apiKey;
        }
        $curl = curl_init($this->url . '/chat/completions');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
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
