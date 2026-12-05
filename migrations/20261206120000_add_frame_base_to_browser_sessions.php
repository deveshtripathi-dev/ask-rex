<?php

use Phinx\Migration\AbstractMigration;

/**
 * The live view numbers frames per runner browser from 1, and the chat asks for frames newer than the last one it saw.
 * frame_base (set when a browser opens) keeps the numbers the chat sees rising across browsers, so a new browser's
 * pages always replace the old one's.
 */
class AddFrameBaseToBrowserSessions extends AbstractMigration
{
    public function change(): void
    {
        $this->table('ai_browser_sessions')
            ->addColumn('frame_base', 'biginteger', ['default' => 0, 'after' => 'feed_n'])
            ->update();
    }
}
