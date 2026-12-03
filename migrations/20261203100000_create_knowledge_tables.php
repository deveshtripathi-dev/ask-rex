<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Phase 2: the knowledge base in the brain, shared by all REX servers (no server_id). ai_knowledge, ai_knowledge_modules
 * and ai_module_summaries have the same columns as in REX (rex3-backoffice-v2 RD-391 migrations), so they can be copied
 * over once (bin/knowledge.php import). ai_knowledge_chunks holds the parts of each ticket with their embedding, for
 * the vector half of the hybrid search; similarity is computed in the brain (MySQL 8 has no vector search).
 */
class CreateKnowledgeTables extends AbstractMigration
{
    private const OPTIONS = ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'];

    public function change(): void
    {
        $this->table('ai_knowledge', self::OPTIONS)
            ->addColumn('jira_key', 'string', ['limit' => 32])
            ->addColumn('title', 'string', ['limit' => 255])
            ->addColumn('kind', 'string', ['limit' => 32])
            ->addColumn('issue_type', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('status', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('resolution', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('labels', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('parent', 'string', ['limit' => 300, 'null' => true])
            ->addColumn('links', 'text', ['null' => true])
            ->addColumn('newer_related', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('keywords', 'text', ['null' => true])
            ->addColumn('content', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM])
            ->addColumn('jira_created_at', 'datetime', ['null' => true])
            ->addColumn('jira_updated_at', 'datetime', ['null' => true])
            ->addColumn('synced_at', 'datetime')
            ->addColumn('tagged_at', 'datetime', ['null' => true])
            ->addColumn('hidden', 'boolean', ['default' => 0])
            ->addIndex(['jira_key'], ['unique' => true, 'name' => 'uq_ai_knowledge_key'])
            ->addIndex(['jira_updated_at'], ['name' => 'idx_ai_knowledge_updated'])
            ->addIndex(['title', 'keywords', 'content'], ['type' => 'fulltext', 'name' => 'ft_ai_knowledge'])
            ->addIndex(['title'], ['type' => 'fulltext', 'name' => 'ft_ai_knowledge_title'])
            ->create();

        $this->table('ai_knowledge_modules', self::OPTIONS)
            ->addColumn('jira_key', 'string', ['limit' => 32])
            ->addColumn('module_key', 'string', ['limit' => 40])
            ->addColumn('source', 'enum', ['values' => ['code', 'text', 'link', 'manual']])
            ->addColumn('score', 'decimal', ['precision' => 6, 'scale' => 2, 'default' => 0])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['jira_key', 'module_key'], ['unique' => true, 'name' => 'uq_ai_knowledge_modules'])
            ->addIndex(['module_key'], ['name' => 'idx_ai_knowledge_modules_module'])
            ->create();

        $this->table('ai_module_summaries', self::OPTIONS)
            ->addColumn('module_key', 'string', ['limit' => 40])
            ->addColumn('version', 'integer')
            ->addColumn('status', 'enum', ['values' => ['draft', 'approved', 'archived', 'rejected'], 'default' => 'draft'])
            ->addColumn('summary', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM])
            ->addColumn('built_from', 'text', ['null' => true])
            ->addColumn('newest_ticket_at', 'datetime', ['null' => true])
            ->addColumn('model', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('check_status', 'enum', ['values' => ['passed', 'flagged', 'skipped'], 'null' => true])
            ->addColumn('check_notes', 'text', ['null' => true])
            ->addColumn('conversation_id', 'integer', ['null' => true])
            ->addColumn('created_by', 'integer', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('edited', 'boolean', ['default' => 0])
            ->addColumn('auto_approved', 'boolean', ['default' => 0])
            ->addColumn('reviewed_by', 'integer', ['null' => true])
            ->addColumn('reviewed_at', 'datetime', ['null' => true])
            ->addColumn('review_note', 'string', ['limit' => 500, 'null' => true])
            ->addIndex(['module_key', 'status'], ['name' => 'idx_ai_module_summaries_module'])
            ->create();

        $this->table('ai_knowledge_chunks', self::OPTIONS)
            ->addColumn('jira_key', 'string', ['limit' => 32])
            ->addColumn('chunk_no', 'integer')
            ->addColumn('text', 'text')
            ->addColumn('model', 'string', ['limit' => 64])
            ->addColumn('dimensions', 'integer')
            ->addColumn('embedding', 'blob')
            ->addColumn('content_hash', 'char', ['limit' => 40])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['jira_key', 'chunk_no'], ['unique' => true, 'name' => 'uq_ai_knowledge_chunks'])
            ->addIndex(['model'], ['name' => 'idx_ai_knowledge_chunks_model'])
            ->create();
    }
}
