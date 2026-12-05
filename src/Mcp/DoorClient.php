<?php

namespace AskRex\Mcp;

/**
 * Calls the door of one REX server as one user (docs/contracts/door-protocol.md): JSON-RPC 2.0 over HTTPS POST, signed
 * with the server secret, with the user token REX signed for this question.
 */
class DoorClient
{
    private const TIMEOUT = 35;

    private string $url;
    private string $serverId;
    private string $secret;
    private string $userToken;
    private string $requestId;
    private int $conversationId;
    private int $nextId = 1;

    /**
     * @param int $conversationId the brain's conversation of this question: the door stores a proposal with it, and
     *                            REX reports the result of its Confirm there
     */
    public function __construct(string $url, string $serverId, string $secret, string $userToken, string $requestId, int $conversationId = 0)
    {
        $this->url = $url;
        $this->serverId = $serverId;
        $this->secret = $secret;
        $this->userToken = $userToken;
        $this->requestId = $requestId;
        $this->conversationId = $conversationId;
    }

    /**
     * initialize: facts about the server and the user (rex.facts, for the brain's prompt), capabilities and server info;
     * older doors and the app door send their own system prompt (rex.systemBlocks).
     *
     * @param bool $browser "Test in browser" is on (older doors then add their browser-testing instructions)
     * @return array<string, mixed>
     */
    public function initialize(bool $browser = false): array
    {
        $params = ['protocolVersion' => '2025-06-18', 'clientInfo' => ['name' => 'ask-rex', 'version' => '1.0']];
        if ($browser) {
            $params['_meta'] = ['askrex/browser' => true];
        }
        return $this->call('initialize', $params);
    }

    /** @return array<int, array<string, mixed>> the tools this user may use on this server */
    public function listTools(): array
    {
        return (array) ($this->call('tools/list', [])['tools'] ?? []);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> content, structuredContent, isError
     */
    public function callTool(string $name, array $arguments): array
    {
        $params = ['name' => $name, 'arguments' => (object) $arguments];
        if ($this->conversationId > 0) {
            $params['_meta'] = ['askrex/conversationId' => $this->conversationId];
        }
        return $this->call('tools/call', $params);
    }

    /**
     * A door method of Ask REX's own (askrex/browserLogin, askrex/browserLogout; docs/contracts/door-protocol.md).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed> the result
     */
    public function request(string $method, array $params): array
    {
        if (strpos($method, 'askrex/') !== 0) {
            throw new \InvalidArgumentException('Only askrex/ methods can be called this way.');
        }
        return $this->call($method, $params);
    }

    /**
     * One JSON-RPC call; throws DoorException for transport errors and JSON-RPC errors.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed> the result
     */
    private function call(string $method, array $params): array
    {
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method, 'params' => (object) $params]);
        $timestamp = time();
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->userToken,
            'X-AskRex-Token: ' . $this->userToken,
            'X-AskRex-Server: ' . $this->serverId,
            'X-AskRex-Timestamp: ' . $timestamp,
            'X-AskRex-Signature: ' . hash_hmac('sha256', $timestamp . "\n" . $body, $this->secret),
            'X-AskRex-Request: ' . $this->requestId,
        ];
        $curl = curl_init($this->url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false || $status !== 200) {
            throw new DoorException("Door $method failed: " . ($error ?: "HTTP $status"));
        }
        $data = json_decode((string) $response, true);
        if (!is_array($data)) {
            throw new DoorException("Door $method returned no valid JSON.");
        }
        if (isset($data['error'])) {
            throw new DoorException("Door $method: " . ($data['error']['message'] ?? 'error'), (int) ($data['error']['code'] ?? 0));
        }
        return (array) ($data['result'] ?? []);
    }
}
