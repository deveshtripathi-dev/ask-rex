<?php

namespace AskRex\Engine;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Proposed write actions (ai_actions). A tool only proposes an action; it runs when the user
 * confirms it in the panel (Controller\Assistant::confirmAction), never directly from the model.
 */
class ActionStore
{
    public function create(int $conversationId, int $userId, string $action, array $payload): int
    {
        $now = date('Y-m-d H:i:s');
        return (int) DB::table('ai_actions')->insertGetId([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'action' => $action,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * A pending action of this user, or null.
     */
    public function findPending(int $actionId, int $userId): ?object
    {
        $action = DB::table('ai_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->where('status', 'pending')
            ->first();
        if ($action !== null) {
            $action->payload = json_decode($action->payload, true);
        }
        return $action;
    }

    /**
     * Takes a pending action for running, atomically: only the first Confirm gets true, so a double click or a second
     * tab cannot run it twice. The status becomes confirmed now; finish() records the result, or failed.
     */
    public function claim(int $actionId, int $userId): bool
    {
        return DB::table('ai_actions')->where('id', $actionId)->where('user_id', $userId)->where('status', 'pending')
            ->update(['status' => 'confirmed', 'updated_at' => date('Y-m-d H:i:s')]) === 1;
    }

    public function finish(int $actionId, string $status, array $result): void
    {
        DB::table('ai_actions')->where('id', $actionId)->update([
            'status' => $status,
            'result' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
