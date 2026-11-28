<?php

namespace AskRex\Chat;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Questions asked in the field app, by the request id the app sends with each question (ai_app_requests, per REX server).
 * A phone that lost its connection while waiting asks again with the same id, or asks for the outcome (/v1/app/result),
 * and gets the stored answer instead of a second answer.
 */
class AppRequests
{
    /** Request rows are kept this long; the app only asks for an answer shortly after the question. */
    private const KEEP_DAYS = 7;

    private string $serverId;

    public function __construct(string $serverId)
    {
        $this->serverId = $serverId;
    }

    /** The request, or null when the user did not send it. */
    public function find(int $userId, string $requestId): ?object
    {
        return $this->table()->where('user_id', $userId)->where('request_id', $requestId)->first();
    }

    /** Registers a new question; false when the user already sent this request id. */
    public function start(int $userId, string $requestId): bool
    {
        if ($this->find($userId, $requestId) !== null) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        try {
            DB::table('ai_app_requests')->insert(['server_id' => $this->serverId, 'user_id' => $userId, 'request_id' => $requestId,
                'status' => 'running', 'created_at' => $now, 'updated_at' => $now]);
        } catch (\Illuminate\Database\QueryException $e) {
            return false; // the same request arrived twice at the same moment (unique key)
        }
        $this->table()->where('created_at', '<', gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400))->delete();
        return true;
    }

    public function finish(int $userId, string $requestId, int $conversationId, int $messageId): void
    {
        $this->update($userId, $requestId, ['status' => 'done', 'conversation_id' => $conversationId, 'message_id' => $messageId]);
    }

    public function fail(int $userId, string $requestId, ?int $conversationId, string $error): void
    {
        $this->update($userId, $requestId, ['status' => 'failed', 'conversation_id' => $conversationId, 'error' => mb_substr($error, 0, 500)]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(int $userId, string $requestId, array $values): void
    {
        $this->table()->where('user_id', $userId)->where('request_id', $requestId)->update($values + ['updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return DB::table('ai_app_requests')->where('server_id', $this->serverId);
    }
}
