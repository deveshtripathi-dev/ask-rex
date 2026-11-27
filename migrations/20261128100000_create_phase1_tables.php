<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Phase 1 tables of the central Ask REX database: the server registry, and the conversation tables moved from REX
 * (shared-library RD-391 migrations) with the same columns plus `server_id` on every per-client table, because user ids
 * repeat across REX servers. Knowledge, test and QC tables follow in later phases.
 */
class CreatePhase1Tables extends AbstractMigration
{
    private const OPTIONS = ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'];

    public function change(): void
    {
        $this->table('servers', self::OPTIONS + ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'string', ['limit' => 64])
            ->addColumn('name', 'string', ['limit' => 190])
            ->addColumn('environment', 'enum', ['values' => ['production', 'test', 'development'], 'default' => 'production'])
            ->addColumn('backoffice_door_url', 'string', ['limit' => 255])
            ->addColumn('app_door_url', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('secret_encrypted', 'string', ['limit' => 255])
            ->addColumn('allowed_providers', 'json', ['null' => true])
            ->addColumn('monthly_budget_usd', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => true])
            ->addColumn('status', 'enum', ['values' => ['active', 'paused', 'retired'], 'default' => 'paused'])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->create();

        $this->table('ai_conversations', self::OPTIONS)
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('user_id', 'integer')
            ->addColumn('title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('provider', 'string', ['limit' => 16, 'null' => true])
            ->addColumn('source', 'string', ['limit' => 16, 'default' => 'backoffice'])
            ->addColumn('page_context', 'text', ['null' => true])
            ->addColumn('is_deleted', 'boolean', ['default' => 0])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['server_id', 'user_id', 'is_deleted', 'updated_at'], ['name' => 'idx_ai_conversations_history'])
            ->create();

        $this->table('ai_messages', self::OPTIONS)
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('conversation_id', 'integer')
            ->addColumn('user_id', 'integer')
            ->addColumn('role', 'string', ['limit' => 16])
            ->addColumn('content', 'text', ['limit' => MysqlAdapter::TEXT_LONG])
            ->addColumn('display', 'text', ['limit' => MysqlAdapter::TEXT_LONG, 'null' => true])
            ->addColumn('provider', 'string', ['limit' => 16, 'null' => true])
            ->addColumn('model', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('input_tokens', 'integer', ['default' => 0])
            ->addColumn('output_tokens', 'integer', ['default' => 0])
            ->addColumn('cache_read_tokens', 'integer', ['default' => 0])
            ->addColumn('cache_write_tokens', 'integer', ['default' => 0])
            ->addColumn('cost_usd', 'decimal', ['precision' => 12, 'scale' => 6, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['conversation_id'], ['name' => 'idx_ai_messages_conversation'])
            ->addIndex(['server_id', 'user_id', 'created_at'], ['name' => 'idx_ai_messages_user_created'])
            ->addIndex(['server_id', 'created_at'], ['name' => 'idx_ai_messages_server_created'])
            ->create();

        $this->table('ai_attachments', self::OPTIONS)
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('user_id', 'integer')
            ->addColumn('conversation_id', 'integer', ['null' => true])
            ->addColumn('name', 'string', ['limit' => 255])
            ->addColumn('kind', 'enum', ['values' => ['image', 'pdf', 'text', 'sheet']])
            ->addColumn('mime', 'string', ['limit' => 100])
            ->addColumn('size', 'integer')
            ->addColumn('content', 'blob', ['limit' => MysqlAdapter::BLOB_LONG, 'null' => true])
            ->addColumn('text', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['server_id', 'user_id', 'created_at'], ['name' => 'idx_ai_attachments_user'])
            ->addIndex(['conversation_id'], ['name' => 'idx_ai_attachments_conversation'])
            ->create();

        $this->table('ai_actions', self::OPTIONS)
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('conversation_id', 'integer')
            ->addColumn('user_id', 'integer')
            ->addColumn('action', 'string', ['limit' => 64])
            ->addColumn('payload', 'text', ['limit' => MysqlAdapter::TEXT_LONG])
            ->addColumn('status', 'enum', ['values' => ['pending', 'confirmed', 'cancelled', 'failed'], 'default' => 'pending'])
            ->addColumn('result', 'text', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['server_id', 'user_id', 'status'], ['name' => 'idx_ai_actions_user_status'])
            ->create();

        $this->table('ai_app_requests', self::OPTIONS)
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('user_id', 'integer')
            ->addColumn('request_id', 'string', ['limit' => 64])
            ->addColumn('conversation_id', 'integer', ['null' => true])
            ->addColumn('message_id', 'integer', ['null' => true])
            ->addColumn('status', 'enum', ['values' => ['running', 'done', 'failed'], 'default' => 'running'])
            ->addColumn('error', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['server_id', 'user_id', 'request_id'], ['unique' => true, 'name' => 'idx_ai_app_requests_request'])
            ->addIndex(['created_at'], ['name' => 'idx_ai_app_requests_created'])
            ->create();

        $this->table('ai_stop_requests', self::OPTIONS + ['id' => false, 'primary_key' => ['server_id', 'user_id', 'request_id']])
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('user_id', 'integer')
            ->addColumn('request_id', 'string', ['limit' => 64])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['created_at'], ['name' => 'idx_ai_stop_requests_created'])
            ->create();
    }
}
