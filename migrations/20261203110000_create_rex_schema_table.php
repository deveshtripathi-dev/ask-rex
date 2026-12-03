<?php

use Phinx\Migration\AbstractMigration;

/**
 * Phase 2: a snapshot of the REX database's structure (column names per table, right names), for checking the names a
 * module summary mentions. Names only, never data. Taken from one REX server with bin/knowledge.php schema; the
 * brain has no REX database login of its own. Each snapshot replaces the previous one.
 */
class CreateRexSchemaTable extends AbstractMigration
{
    public function change(): void
    {
        $this->table('ai_rex_schema', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('kind', 'enum', ['values' => ['column', 'right']])
            ->addColumn('table_name', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('name', 'string', ['limit' => 191])
            ->addColumn('data_type', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('taken_at', 'datetime')
            ->addIndex(['kind', 'name'], ['name' => 'idx_ai_rex_schema_name'])
            ->addIndex(['table_name'], ['name' => 'idx_ai_rex_schema_table'])
            ->create();
    }
}
