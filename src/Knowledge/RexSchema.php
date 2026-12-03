<?php

namespace AskRex\Knowledge;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * The REX database's structure as the brain knows it: a snapshot of the column names per table and the right names
 * (table ai_rex_schema), taken from one REX server with a read-only login (bin/knowledge.php schema). Used to check the
 * table, column and right names a module summary mentions, in place of REX's CodeFacts reading information_schema
 * directly. Names only: no rows of the REX database are copied.
 */
class RexSchema
{
    /** @var array<string, string[]>|null table => columns, loaded once */
    private ?array $columns = null;
    /** @var array<string, bool>|null lower-case column name => true */
    private ?array $columnNames = null;
    /** @var array<string, bool>|null lower-case right name => true */
    private ?array $rights = null;

    /**
     * A PDO login on a REX database from the db section of its config.inc.php; the db_readonly user when the config
     * has one (the snapshot only reads information_schema and the rights table).
     *
     * @param array<string, mixed> $rexConfig the whole REX config.inc.php array
     */
    public static function connect(array $rexConfig): \PDO
    {
        $db = (array) ($rexConfig['db'] ?? []);
        $readonly = (array) ($rexConfig['db_readonly'] ?? []);
        $user = (string) (($readonly['user'] ?? '') ?: ($db['user'] ?? ''));
        $password = (string) (($readonly['user'] ?? '') !== '' ? ($readonly['password'] ?? '') : ($db['password'] ?? ''));
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'] ?? '127.0.0.1', (int) ($db['port'] ?? 3306), $db['name'] ?? '');
        return new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Replaces the snapshot with the structure of the REX database behind $rex.
     *
     * @return array{tables: int, columns: int, rights: int}
     */
    public function snapshot(\PDO $rex): array
    {
        $columns = $rex->query(
            'SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION'
        )->fetchAll(\PDO::FETCH_NUM);
        $rights = $rex->query('SELECT DISTINCT name FROM rights WHERE name IS NOT NULL AND name <> \'\'')->fetchAll(\PDO::FETCH_COLUMN);
        if (empty($columns)) {
            throw new \RuntimeException('The REX login sees no tables: check the database name and the login.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $rows = [];
        foreach ($columns as [$table, $column, $type]) {
            $rows[] = ['kind' => 'column', 'table_name' => $table, 'name' => $column, 'data_type' => $type, 'taken_at' => $now];
        }
        foreach ($rights as $right) {
            $rows[] = ['kind' => 'right', 'table_name' => null, 'name' => mb_substr((string) $right, 0, 191), 'data_type' => null, 'taken_at' => $now];
        }
        DB::connection()->transaction(function () use ($rows) {
            DB::table('ai_rex_schema')->delete();
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('ai_rex_schema')->insert($chunk);
            }
        });
        $this->columns = null;
        $this->columnNames = null;
        $this->rights = null;
        return ['tables' => count(array_unique(array_column($columns, 0))), 'columns' => count($columns), 'rights' => count($rights)];
    }

    /** When the snapshot was taken (UTC), or null when there is none: names can then not be checked. */
    public function takenAt(): ?string
    {
        $value = DB::table('ai_rex_schema')->max('taken_at');
        return $value === null ? null : (string) $value;
    }

    /** @return string[] table names */
    public function tables(): array
    {
        return array_keys($this->load());
    }

    /** @return string[] the columns of a table, empty when the table does not exist */
    public function columns(string $table): array
    {
        return $this->load()[$table] ?? [];
    }

    public function hasTable(string $name): bool
    {
        return isset($this->load()[$name]);
    }

    /** Whether any table has a column of this name (case-insensitive, as MySQL compares names). */
    public function hasColumn(string $name): bool
    {
        if ($this->columnNames === null) {
            $this->columnNames = [];
            foreach ($this->load() as $columns) {
                foreach ($columns as $column) {
                    $this->columnNames[mb_strtolower($column)] = true;
                }
            }
        }
        return isset($this->columnNames[mb_strtolower($name)]);
    }

    /** Whether a right of this name exists (case-insensitive). */
    public function hasRight(string $name): bool
    {
        if ($this->rights === null) {
            $this->rights = [];
            foreach (DB::table('ai_rex_schema')->where('kind', 'right')->pluck('name')->all() as $right) {
                $this->rights[mb_strtolower((string) $right)] = true;
            }
        }
        return isset($this->rights[mb_strtolower($name)]);
    }

    /** @return array<string, string[]> */
    private function load(): array
    {
        if ($this->columns === null) {
            $this->columns = [];
            foreach (DB::table('ai_rex_schema')->where('kind', 'column')->orderBy('id')->get(['table_name', 'name']) as $row) {
                $this->columns[(string) $row->table_name][] = (string) $row->name;
            }
        }
        return $this->columns;
    }
}
