<?php

namespace AskRex\Knowledge;

/**
 * What the code and the database say about a module, for writing and checking its summary:
 *  - facts(): the module's files at the main branch (development_features) with the rights they check, the config
 *    keys they read, the option flags in their UI code, the database tables they use and those tables' columns;
 *  - check(): whether names a summary mentions (tables, columns, rights, settings, option labels) exist in the code
 *    or the database.
 * A port of REX's Assistant\Knowledge\CodeFacts: the code comes from the brain's own checkouts (CodeFiles), the
 * database names from the schema snapshot (RexSchema), because the brain has no REX database login. Without
 * checkouts available() is false and nothing is checked.
 */
class CodeFacts
{
    private const MAX_FILES = 80;
    private const MAX_TABLES = 15;

    private CodeFiles $code;
    private RexSchema $schema;
    /** @var array<string, string> lower-case table name => table name */
    private array $tables = [];
    /** @var array<string, string[]> lower-case name => where it was found, cached per check */
    private array $found = [];

    public function __construct(CodeFiles $code, RexSchema $schema)
    {
        $this->code = $code;
        $this->schema = $schema;
    }

    public function available(): bool
    {
        return !empty($this->code->names());
    }

    /**
     * The module's code and database facts as text for the model.
     */
    public function facts(string $module): string
    {
        $files = $this->moduleFiles($module);
        if (empty($files)) {
            return 'No code files are mapped to this module.';
        }
        $rights = [];
        $config = [];
        $flags = [];
        $tables = [];
        foreach ($files as $repo => $paths) {
            foreach ($this->code->grepOnly($repo, 'checkRight\\(["\'][A-Za-z0-9_.-]+', $paths) as $hit) {
                $rights[preg_replace('/^checkRight\\(["\']/', '', $hit)] = true;
            }
            foreach ($this->code->grepOnly($repo, 'get\\(["\'][a-z_]+\\.[a-z0-9_.]+', $paths) as $hit) {
                $config[preg_replace('/^get\\(["\']/', '', $hit)] = true;
            }
            foreach ($this->code->grepOnly($repo, '\\b[a-z]+(_[a-z]+)+\\s*:\\s*(true|false)', $paths) as $hit) {
                $flags[preg_replace('/\\s*:.*$/', '', $hit)] = true;
            }
            $pattern = '(FROM|JOIN|INTO|UPDATE|table\\()\\s*[`\'"]?[a-z_][a-z0-9_]+';
            foreach ($this->code->grepOnly($repo, $pattern, $paths, 2000) as $hit) {
                $tables[strtolower((string) preg_replace('/^(FROM|JOIN|INTO|UPDATE|table\\()\\s*[`\'"]?/i', '', $hit))] = true;
            }
        }
        $tables = array_slice(array_keys(array_intersect_key($tables, $this->dbTables())), 0, self::MAX_TABLES);
        $lines = ['Files (repository: paths):'];
        foreach ($files as $repo => $paths) {
            $lines[] = "- $repo: " . implode(', ', $paths);
        }
        $lines[] = 'Rights checked in these files: ' . (implode(', ', array_keys($rights)) ?: 'none');
        $lines[] = 'Config keys read: ' . (implode(', ', array_keys($config)) ?: 'none');
        $lines[] = 'Option flags in their UI code: ' . (implode(', ', array_keys($flags)) ?: 'none');
        $lines[] = 'Database tables used, with their columns:';
        foreach ($tables as $table) {
            $lines[] = "- `$table`: " . implode(', ', $this->schema->columns($this->dbTables()[$table]));
        }
        return implode("\n", $lines);
    }

    /**
     * Names in a summary that are not in the code or the database: everything in backticks and words with an
     * underscore or two dashes (rights, settings, tables). Labels and behaviour are checked by SummaryVerifier.
     *
     * @return array{checked: int, missing: string[], found: array<string, string[]>}
     */
    public function check(string $summary): array
    {
        $names = [];
        preg_match_all('/`([^`]{2,80})`/', $summary, $code);
        foreach ($code[1] as $name) {
            foreach ($this->nameParts($name) as $part) {
                $names[$part] = true;
            }
        }
        preg_match_all('/(?<![\w`])([a-z][a-z0-9]*(?:[_-][a-z0-9]+)+)(?![\w`])/', $summary, $words);
        foreach ($words[1] as $word) {
            // Dates, ticket keys and ordinary hyphenated English ("check-in", "built-in") are not names.
            if (strpos($word, '_') !== false || substr_count($word, '-') >= 2) {
                $names[$word] = true;
            }
        }
        $missing = [];
        $found = [];
        foreach (array_keys($names) as $name) {
            $hits = $this->whereFound((string) $name);
            if (empty($hits)) {
                $missing[] = (string) $name;
            } else {
                $found[(string) $name] = $hits;
            }
        }
        return ['checked' => count($names), 'missing' => $missing, 'found' => $found];
    }

    /**
     * Up to 3 places a name or phrase is found: "repo/path:line: text", or "database: ...".
     *
     * @return string[]
     */
    public function whereFound(string $name): array
    {
        $key = mb_strtolower($name);
        if (isset($this->found[$key])) {
            return $this->found[$key];
        }
        $hits = [];
        if (isset($this->dbTables()[$key])) {
            $hits[] = "database: table $key";
        } else {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $key) && $this->schema->hasColumn($key)) {
                $hits[] = "database: column $key";
            }
            // REX right names use dashes and dots (backoffice-campaign-management, api-scope-data).
            if (preg_match('/^[a-z0-9_.-]+$/', $key) && $this->schema->hasRight($key)) {
                $hits[] = "database: right $key";
            }
        }
        if (empty($hits)) {
            foreach ($this->code->names() as $repo) {
                foreach ($this->code->search($repo, $name, 3) as $line) {
                    $hits[] = "$repo/$line";
                }
                if (count($hits) >= 3) {
                    break;
                }
            }
        }
        return $this->found[$key] = array_slice($hits, 0, 3);
    }

    /**
     * Where the labels a summary names (bold or italic list items such as "**Show all units:**", screen paths split at
     * ">") are found in the code, translations included, as evidence for SummaryVerifier.
     *
     * @return array<string, string[]> label => places found (empty = not found)
     */
    public function labelEvidence(string $summary, int $max = 40): array
    {
        preg_match_all('/(?:\*\*|(?<!\*)\*)([^*\n]{3,70}?)(?::)?(?:\*\*|\*)/', $summary, $matches);
        $evidence = [];
        foreach ($matches[1] as $label) {
            foreach (array_map('trim', explode('>', trim($label, " :"))) as $part) {
                if ($part !== '' && str_word_count($part) <= 6 && !isset($evidence[$part]) && count($evidence) < $max) {
                    $evidence[$part] = $this->whereFound($part);
                }
            }
        }
        return $evidence;
    }

    /**
     * `location_meta.status` -> location_meta, status; `GET /v2/locations` -> /v2/locations; `survey_#` -> survey_
     *
     * @return string[]
     */
    private function nameParts(string $name): array
    {
        $name = trim(preg_replace('/^(GET|POST|PUT|PATCH|DELETE)\\s+/', '', $name) ?? '');
        if (preg_match('/[<>|#{}]/', $name)) {
            $name = (string) preg_split('/[<>|#{}]/', $name)[0];
        }
        if (preg_match('/^[a-z_][a-z0-9_]*\\.[a-z_][a-z0-9_]*$/i', $name)) {
            return explode('.', $name);
        }
        return strlen(trim($name, ' ._/')) >= 3 ? [trim($name)] : [];
    }

    /**
     * Files of the module's repositories that match its paths, per repository.
     *
     * @return array<string, string[]>
     */
    private function moduleFiles(string $module): array
    {
        $definition = Modules::ALL[$module];
        $files = [];
        $count = 0;
        foreach ($definition['repos'] ?? Modules::BACKOFFICE_REPOS as $repo) {
            if (!in_array($repo, $this->code->names(), true)) {
                continue;
            }
            foreach ($this->code->files($repo) as $path) {
                if ($count >= self::MAX_FILES || preg_match(Modules::IGNORED_PATHS, $path)) {
                    continue;
                }
                foreach ($definition['paths'] as $pattern) {
                    if (preg_match($pattern, $path)) {
                        $files[$repo][] = $path;
                        $count++;
                        break;
                    }
                }
            }
        }
        return $files;
    }

    /**
     * @return array<string, string> lower-case table name => table name, from the schema snapshot
     */
    private function dbTables(): array
    {
        if (empty($this->tables)) {
            foreach ($this->schema->tables() as $table) {
                $this->tables[strtolower($table)] = $table;
            }
        }
        return $this->tables;
    }
}
