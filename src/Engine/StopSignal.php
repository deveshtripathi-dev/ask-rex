<?php

namespace AskRex\Engine;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * "Stop" for a running Ask REX question. The chat sends a request id with each question; the stop endpoint leaves a flag
 * for it, which the running AgentLoop sees before its next AI call or tool and then ends the answer.
 *
 * Moved from REX, where the flag was a temp file. The central service may run on more than one node, so the flag is a row
 * in ai_stop_requests, per REX server and user.
 */
class StopSignal
{
    public static function validId(string $requestId): bool
    {
        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $requestId) === 1;
    }

    public static function request(string $serverId, int $userId, string $requestId): void
    {
        if (self::validId($requestId)) {
            DB::table('ai_stop_requests')->insertOrIgnore([
                'server_id' => $serverId, 'user_id' => $userId, 'request_id' => $requestId, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    public static function requested(string $serverId, int $userId, string $requestId): bool
    {
        return DB::table('ai_stop_requests')->where('server_id', $serverId)->where('user_id', $userId)
            ->where('request_id', $requestId)->exists();
    }

    /** Removes the flag of a finished question, and flags older than an hour (a stop that came after the answer). */
    public static function clear(string $serverId, int $userId, string $requestId): void
    {
        DB::table('ai_stop_requests')->where('server_id', $serverId)->where('user_id', $userId)->where('request_id', $requestId)->delete();
        DB::table('ai_stop_requests')->where('created_at', '<', gmdate('Y-m-d H:i:s', time() - 3600))->delete();
    }
}
