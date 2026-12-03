<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * One-time copy of the knowledge base from a REX database into the brain: the tickets (ai_knowledge), their modules
 * (ai_knowledge_modules) and the approved module summaries. Safe to run again: tickets are updated by key, a ticket's
 * modules are replaced, a summary version already copied is skipped. The REX database is only read.
 */
class KnowledgeImport
{
    private const PAGE = 500;

    private \PDO $rex;

    public function __construct(\PDO $rex)
    {
        $this->rex = $rex;
    }

    /**
     * @param array<string, mixed> $db the db section of a REX config.inc.php (host, port, name, user, password)
     */
    public static function fromRexConfig(array $db): self
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'] ?? '127.0.0.1', (int) ($db['port'] ?? 3306), $db['name'] ?? '');
        return new self(new \PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
    }

    /** @return array{tickets: int, modules: int, summaries: int} */
    public function run(): array
    {
        $tickets = 0;
        for ($offset = 0;; $offset += self::PAGE) {
            $rows = $this->rex->query('SELECT * FROM ai_knowledge ORDER BY id LIMIT ' . self::PAGE . ' OFFSET ' . $offset)->fetchAll(\PDO::FETCH_ASSOC);
            if (empty($rows)) {
                break;
            }
            DB::connection()->transaction(function () use ($rows) {
                foreach ($rows as $row) {
                    unset($row['id']);
                    DB::table('ai_knowledge')->updateOrInsert(['jira_key' => $row['jira_key']], $row);
                }
            });
            $tickets += count($rows);
        }
        $modules = $this->rex->query('SELECT jira_key, module_key, source, score, created_at FROM ai_knowledge_modules')->fetchAll(\PDO::FETCH_ASSOC);
        DB::connection()->transaction(function () use ($modules) {
            DB::table('ai_knowledge_modules')->whereIn('jira_key', array_unique(array_column($modules, 'jira_key')))->delete();
            foreach (array_chunk($modules, self::PAGE) as $chunk) {
                DB::table('ai_knowledge_modules')->insert($chunk);
            }
        });
        $summaries = 0;
        // Once the brain writes summaries itself (they keep their brain conversation id; copied ones have none),
        // REX's are not copied any more: an older REX version would otherwise replace the brain's own.
        $brainWrites = DB::table('ai_module_summaries')->whereNotNull('conversation_id')->exists();
        foreach ($brainWrites ? [] : $this->rex->query("SELECT * FROM ai_module_summaries WHERE status = 'approved'")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            unset($row['id']);
            // A REX conversation id means nothing in the brain.
            $row['conversation_id'] = null;
            if (!DB::table('ai_module_summaries')->where('module_key', $row['module_key'])->where('version', $row['version'])->exists()) {
                DB::table('ai_module_summaries')->insert($row);
                $summaries++;
            }
        }
        return ['tickets' => $tickets, 'modules' => count($modules), 'summaries' => $summaries];
    }
}
