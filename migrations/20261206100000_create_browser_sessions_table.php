<?php

use Phinx\Migration\AbstractMigration;

/**
 * Phase 5: the central test browser. One row per REX server and user: the open browser in the runner, the login the
 * door made for the server's browser-test user (needed to end it), and the live feed of actions the chat shows.
 */
class CreateBrowserSessionsTable extends AbstractMigration
{
    public function change(): void
    {
        $this->table('ai_browser_sessions', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('server_id', 'string', ['limit' => 64])
            ->addColumn('user_id', 'integer')
            ->addColumn('runner_session', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('login', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('feed', 'text', ['null' => true])
            ->addColumn('feed_n', 'integer', ['default' => 0])
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['server_id', 'user_id'], ['unique' => true, 'name' => 'uq_ai_browser_sessions_user'])
            ->create();
    }
}
