<?php

namespace AskRex\Engine;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;

/**
 * Persists assistant conversations (ai_conversations / ai_messages) of one REX server.
 *
 * Moved from REX (TrumanScout\Assistant\ConversationStore). In the central service every row carries the REX server it
 * belongs to (`server_id`) and every query is limited to that server, because user ids repeat across servers.
 *
 * `content` holds the exact Messages API content of each turn, so the history can be sent back unchanged (also the tool
 * calls and the SQL they ran, for auditing). `display` is what the chat panel shows; NULL for internal turns.
 */
class ConversationStore
{
    private string $serverId;
    private Pricing $pricing;

    public function __construct(string $serverId, Pricing $pricing)
    {
        $this->serverId = $serverId;
        $this->pricing = $pricing;
    }

    /**
     * @param string $source where the chat is held: "backoffice" or "app" (the field app)
     */
    public function create(int $userId, string $title, array $pageContext, string $provider, string $source = 'backoffice'): int
    {
        $now = date('Y-m-d H:i:s');
        return (int) DB::table('ai_conversations')->insertGetId([
            'server_id' => $this->serverId,
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 255),
            'provider' => $provider,
            'source' => $source,
            'page_context' => json_encode($pageContext),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Whether the user can open or continue the conversation: on this server, theirs, not deleted and, when a source is
     * given, held there.
     */
    public function belongsTo(int $conversationId, int $userId, ?string $source = null): bool
    {
        $query = $this->conversations()->where('id', $conversationId)->where('user_id', $userId)->where('is_deleted', 0);
        if ($source !== null) {
            $query->where('source', $source);
        }
        return $query->exists();
    }

    /** Renames one of the user's chats; false when it is not theirs or deleted. */
    public function rename(int $conversationId, int $userId, string $title): bool
    {
        if (!$this->belongsTo($conversationId, $userId)) {
            return false;
        }
        $this->conversations()->where('id', $conversationId)->update(['title' => mb_substr($title, 0, 255)]);
        return true;
    }

    /**
     * Soft deletes one of the user's chats (is_deleted = 1), or undoes that. The messages stay for usage, cost and audit.
     */
    public function setDeleted(int $conversationId, int $userId, bool $deleted): bool
    {
        $query = $this->conversations()->where('id', $conversationId)->where('user_id', $userId);
        if (!$query->exists()) {
            return false;
        }
        $query->update(['is_deleted' => $deleted ? 1 : 0, 'deleted_at' => $deleted ? date('Y-m-d H:i:s') : null]);
        return true;
    }

    /** The model provider the conversation was held with (stored content is provider specific). */
    public function provider(int $conversationId): ?string
    {
        return $this->conversations()->where('id', $conversationId)->value('provider');
    }

    /** Another provider answered the first question (ModelRouter fallback): the conversation continues with it. */
    public function setProvider(int $conversationId, string $provider): void
    {
        $this->conversations()->where('id', $conversationId)->update(['provider' => $provider]);
    }

    /**
     * Recent conversations of one source (backoffice or app): id, title, updated_at and the chat mode.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId, int $limit = 30, string $source = 'backoffice'): array
    {
        $rows = $this->conversations()
            ->where('user_id', $userId)
            ->where('source', $source)
            ->where('is_deleted', 0)
            ->where(function ($query) {
                $query->whereNull('page_context')->orWhere(function ($query) {
                    $query->where('page_context', 'NOT LIKE', '%"mode":"qc_verify"%')
                        ->where('page_context', 'NOT LIKE', '%"mode":"knowledge_summary"%');
                });
            })
            ->orderBy('updated_at', 'desc')
            ->limit($limit)
            ->get(['id', 'title', 'updated_at', 'page_context']);
        $list = [];
        foreach ($rows as $row) {
            $context = json_decode((string) $row->page_context, true);
            $list[] = [
                'id' => (int) $row->id,
                'title' => $row->title,
                'updated_at' => $row->updated_at,
                'mode' => is_array($context) && !empty($context['mode']) ? $context['mode'] : 'assistant',
            ];
        }
        return $list;
    }

    /**
     * Messages in Messages API format, oldest first. Decoded as objects so content goes back unchanged.
     *
     * @return array<int, array{role: string, content: mixed}>
     */
    public function apiMessages(int $conversationId): array
    {
        $rows = $this->messages()->where('conversation_id', $conversationId)->orderBy('id')->get(['role', 'content']);
        $messages = [];
        foreach ($rows as $row) {
            $messages[] = ['role' => $row->role, 'content' => json_decode($row->content)];
        }
        return $messages;
    }

    /**
     * Messages the chat panel shows, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function displayMessages(int $conversationId): array
    {
        $rows = $this->messages()
            ->where('conversation_id', $conversationId)
            ->whereNotNull('display')
            ->orderBy('id')
            ->get(['id', 'role', 'display', 'created_at']);
        $messages = [];
        foreach ($rows as $row) {
            $messages[] = array_merge(['id' => (int) $row->id, 'role' => $row->role, 'time' => $row->created_at], json_decode($row->display, true));
        }
        return $messages;
    }

    /**
     * @param mixed $content Messages API content (array or decoded objects)
     * @param array|null $display What the chat panel shows, or null for internal turns
     * @param object|null $usage Token usage of an AI call (Claude format)
     * @param string|null $model The model that answered; with $usage the call's provider and cost are stored
     */
    public function append(int $conversationId, int $userId, string $role, $content, ?array $display, ?object $usage = null, ?string $model = null): int
    {
        $now = date('Y-m-d H:i:s');
        $this->conversations()->where('id', $conversationId)->update(['updated_at' => $now]);
        $row = [
            'server_id' => $this->serverId,
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'role' => $role,
            'content' => self::encode($content),
            'display' => $display === null ? null : self::encode($display),
            'created_at' => $now,
        ];
        if ($usage !== null) {
            $tokens = self::tokens($usage);
            $cost = $model === null ? null : $this->pricing->cost($model, $tokens);
            $row += [
                'provider' => $model === null ? null : self::providerOf($model),
                'model' => $model === null ? null : mb_substr($model, 0, 64),
                'input_tokens' => $tokens['input'],
                'output_tokens' => $tokens['output'],
                'cache_read_tokens' => $tokens['cache_read'],
                'cache_write_tokens' => $tokens['cache_write_5m'] + $tokens['cache_write_1h'],
                'cost_usd' => $cost === null ? null : number_format($cost, 6, '.', ''),
            ];
        }
        return (int) DB::table('ai_messages')->insertGetId($row);
    }

    public function setDisplay(int $messageId, array $display): void
    {
        $this->messages()->where('id', $messageId)->update(['display' => self::encode($display)]);
    }

    /** The panel display of one message, only when it belongs to the user. */
    public function findDisplay(int $messageId, int $userId): ?array
    {
        $display = $this->messages()->where('id', $messageId)->where('user_id', $userId)->value('display');
        return $display === null ? null : json_decode($display, true);
    }

    public function questionsLastHour(int $userId): int
    {
        return $this->messages()
            ->where('user_id', $userId)
            ->where('role', 'user')
            ->whereNotNull('display')
            ->where('created_at', '>=', date('Y-m-d H:i:s', strtotime('-1 hour')))
            ->count();
    }

    /** Estimated cost of all AI calls of this REX server since the first of the month (all its users). */
    public function costThisMonth(): float
    {
        return (float) $this->messages()->where('created_at', '>=', date('Y-m-01 00:00:00'))->sum('cost_usd');
    }

    public function tokensToday(int $userId): int
    {
        return (int) $this->messages()
            ->where('user_id', $userId)
            ->where('created_at', '>=', date('Y-m-d 00:00:00'))
            ->selectRaw('SUM(input_tokens + cache_write_tokens + output_tokens) AS tokens')
            ->value('tokens');
    }

    private function conversations(): Builder
    {
        return DB::table('ai_conversations')->where('server_id', $this->serverId);
    }

    private function messages(): Builder
    {
        return DB::table('ai_messages')->where('server_id', $this->serverId);
    }

    /**
     * JSON for the content and display columns, without 4-byte characters (the column may be utf8mb3).
     *
     * @param mixed $value
     */
    private static function encode($value): string
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return (string) preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $json);
    }

    /**
     * Token counts of one call. Claude splits cache writes by lifetime in usage.cache_creation; without that breakdown
     * they are 5-minute writes.
     *
     * @return array{input: int, output: int, cache_read: int, cache_write_5m: int, cache_write_1h: int}
     */
    private static function tokens(object $usage): array
    {
        $writes = (int) ($usage->cache_creation_input_tokens ?? 0);
        $writes1h = (int) ($usage->cache_creation->ephemeral_1h_input_tokens ?? 0);
        return [
            'input' => (int) ($usage->input_tokens ?? 0),
            'output' => (int) ($usage->output_tokens ?? 0),
            'cache_read' => (int) ($usage->cache_read_input_tokens ?? 0),
            'cache_write_5m' => max(0, $writes - $writes1h),
            'cache_write_1h' => $writes1h,
        ];
    }

    private static function providerOf(string $model): string
    {
        if (strpos($model, 'own/') === 0) {
            return 'own';
        }
        foreach (['claude', 'gemini', 'ollama', 'demo'] as $provider) {
            if (stripos($model, $provider) !== false) {
                return $provider;
            }
        }
        return 'other';
    }
}
