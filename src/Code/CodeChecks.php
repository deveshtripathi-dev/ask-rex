<?php

namespace AskRex\Code;

use AskRex\Support\Config;
use AskRex\Support\Process;

/**
 * Automated checks on the PHP files a ticket changed, as REX's Qa\CodeChecks: syntax (php -l), PSR-12 (phpcs, errors
 * only) and PHPStan level 6. Each check runs on the version before and after the change, and only issues the change
 * introduced are reported, so legacy issues in old files don't drown the result. Files come from the mirror with git
 * show into a temporary folder; the mirror is never changed.
 *
 * The brain's own phpcs and PHPStan run them (a mirror has no vendor folder). Without the repository's classes PHPStan
 * reports unknown classes, but equally before and after, so they cancel out; code.checks.autoload adds an autoloader
 * per repository (e.g. a checkout's vendor/autoload.php) for a sharper result.
 */
class CodeChecks
{
    private const MAX_FILES = 15;
    /** PHPStan messages that the legacy code base has everywhere; not useful for a ticket review. */
    private const PHPSTAN_NOISE = '/no value type specified in iterable type|has no return type specified|with no type specified|has no type specified/';
    /** Without the repository's classes (no code.checks.autoload), PHPStan cannot know them: these messages are noise. */
    private const NO_AUTOLOAD_NOISE = '/unknown class|has invalid (return )?type|does not have a constructor and must be instantiated|'
        . 'undefined (property|method) [^ ]+::|not found\.?$/i';

    private CodeMirror $mirror;
    private string $php;
    private string $bin;
    /** @var array<string, string[]> repo => autoload files for PHPStan */
    private array $autoload;

    public function __construct(CodeMirror $mirror, Config $config)
    {
        $this->mirror = $mirror;
        $this->php = (string) ($config->get('code.checks.php_binary') ?: self::detectPhp());
        $this->bin = dirname(__DIR__, 2) . '/vendor/bin/';
        $this->autoload = array_map(function ($files) {
            return array_values(array_filter((array) $files, 'is_file'));
        }, (array) ($config->get('code.checks.autoload') ?: []));
    }

    /** @return array{files: array<int, array<string, mixed>>, summary: string} */
    public function run(string $repo, string $branchOrCommit): array
    {
        $isCommit = (bool) preg_match('/^[0-9a-f]{7,40}$/i', $branchOrCommit);
        $before = $isCommit ? $branchOrCommit . '^1' : $this->mirror->anchor($repo, $branchOrCommit);
        $files = array_values(array_filter($this->mirror->changedFiles($repo, $branchOrCommit), function ($file) {
            return in_array($file['status'], ['A', 'M'], true) && substr($file['path'], -4) === '.php';
        }));
        if (empty($files)) {
            return ['files' => [], 'summary' => 'No changed PHP files to check.'];
        }
        $skipped = max(0, count($files) - self::MAX_FILES);
        $files = array_slice($files, 0, self::MAX_FILES);

        $tmp = sys_get_temp_dir() . '/askrex-checks-' . bin2hex(random_bytes(6));
        try {
            $old = $this->extract($repo, $before, $files, "$tmp/before");
            $new = $this->extract($repo, $branchOrCommit, $files, "$tmp/after");
            $syntax = $this->syntax($new);
            [$phpcs, $phpstan] = $this->lintAndAnalyse($repo, $old, $new, $tmp);
        } finally {
            $this->remove($tmp);
        }

        $result = [];
        $problems = 0;
        foreach ($files as $file) {
            $path = $file['path'];
            $row = [
                'file' => $path,
                'syntax' => $syntax[$path] ?? 'ok',
                'new_psr12_errors' => $phpcs[$path] ?? [],
                'new_phpstan_errors' => $phpstan[$path] ?? [],
            ];
            $problems += ($row['syntax'] === 'ok' ? 0 : 1) + count($row['new_psr12_errors']) + count($row['new_phpstan_errors']);
            $result[] = $row;
        }
        $summary = count($files) . ' changed PHP file(s) checked' . ($skipped ? " ($skipped more not checked)" : '') . '; '
            . ($problems === 0 ? 'no new syntax, PSR-12 or PHPStan problems introduced.' : "$problems new problem(s) introduced.");
        if (empty($this->autoload[$repo])) {
            $summary .= ' PHPStan ran without this repository\'s classes, so messages about unknown classes, methods and '
                . 'properties are left out; check calls to other classes by reading the code.';
        }
        return ['files' => $result, 'summary' => $summary];
    }

    /**
     * Writes the files at a ref into a temp dir, keeping their paths.
     *
     * @param array<int, array{status: string, path: string}> $files
     * @return array<string, string> repo path => temp file (only files that exist at that ref)
     */
    private function extract(string $repo, string $ref, array $files, string $dir): array
    {
        $map = [];
        foreach ($files as $file) {
            $content = $this->mirror->show($repo, $ref, $file['path']);
            if ($content === null) {
                continue;
            }
            $target = $dir . '/' . $file['path'];
            @mkdir(dirname($target), 0777, true);
            file_put_contents($target, $content);
            $map[$file['path']] = $target;
        }
        return $map;
    }

    /**
     * @param array<string, string> $files
     * @return array<string, string> path => syntax error (only files with an error)
     */
    private function syntax(array $files): array
    {
        $errors = [];
        foreach ($files as $path => $tempFile) {
            [$code, $out, $err] = Process::run([$this->php, '-l', $tempFile], dirname($tempFile), 60);
            if ($code !== 0) {
                $errors[$path] = trim(str_replace($tempFile, $path, $out . ' ' . $err));
            }
        }
        return $errors;
    }

    /**
     * PHPCS and PHPStan on the old and new versions, all four runs at the same time, in the temp folder (so no
     * project's own phpstan.neon or phpcs.xml applies; the standard and level are given here).
     *
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @return array{0: array<string, string[]>, 1: array<string, string[]>} new PSR-12 and new PHPStan issues per path
     */
    private function lintAndAnalyse(string $repo, array $old, array $new, string $tmp): array
    {
        $phpcs = is_file($this->bin . 'phpcs') ? [$this->php, $this->bin . 'phpcs', '--standard=PSR12', '--warning-severity=0', '--report=json'] : null;
        $phpstan = null;
        if (is_file($this->bin . 'phpstan')) {
            $phpstan = [$this->php, '-d', 'memory_limit=2G', $this->bin . 'phpstan', 'analyse', '--level=6', '--no-progress',
                '--error-format=json', '--no-interaction'];
            foreach ($this->autoload[$repo] ?? [] as $file) {
                $phpstan[] = '--autoload-file=' . $file;
            }
        }
        $runs = ['phpcs_old' => [$phpcs, $old], 'phpcs_new' => [$phpcs, $new], 'stan_old' => [$phpstan, $old], 'stan_new' => [$phpstan, $new]];
        $jobs = [];
        foreach ($runs as $key => [$command, $files]) {
            if ($command !== null && !empty($files)) {
                $jobs[$key] = [array_merge($command, array_values($files)), $tmp];
            }
        }
        $results = empty($jobs) ? [] : array_combine(array_keys($jobs), Process::runAll(array_values($jobs), 240));
        $issues = [];
        $noise = self::PHPSTAN_NOISE;
        if (empty($this->autoload[$repo])) {
            $noise = '/' . substr(self::PHPSTAN_NOISE, 1, -1) . '|' . substr(self::NO_AUTOLOAD_NOISE, 1, -2) . '/i';
        }
        foreach ($runs as $key => [, $files]) {
            $issues[$key] = isset($results[$key]) ? $this->parseReport($results[$key][1], $files, strpos($key, 'stan') === 0 ? $noise : null) : [];
        }
        return [
            $this->diffIssues($issues['phpcs_old'], $issues['phpcs_new']),
            $this->diffIssues($issues['stan_old'], $issues['stan_new']),
        ];
    }

    /**
     * Messages per repo path from a PHPCS or PHPStan JSON report (both use files => {messages: [{message}]}).
     *
     * @param array<string, string> $files repo path => temp file
     * @param string|null $noise PHPStan: messages to leave out; null for PHPCS
     * @return array<string, string[]>
     */
    private function parseReport(string $json, array $files, ?string $noise): array
    {
        $byTempFile = [];
        foreach ($files as $path => $tempFile) {
            $byTempFile[self::normalise($tempFile)] = $path;
        }
        $issues = [];
        $report = json_decode($json, true);
        foreach ((array) ($report['files'] ?? []) as $tempFile => $data) {
            $path = $byTempFile[self::normalise((string) $tempFile)] ?? null;
            foreach ((array) ($data['messages'] ?? []) as $message) {
                if ($path !== null && !($noise !== null && preg_match($noise, (string) $message['message']))) {
                    $issues[$path][] = (string) $message['message'];
                }
            }
        }
        return $issues;
    }

    private static function normalise(string $file): string
    {
        return strtolower(str_replace('\\', '/', $file));
    }

    /**
     * Issues in the new version that the old version did not have (compared by message, counting duplicates).
     *
     * @param array<string, string[]> $before
     * @param array<string, string[]> $after
     * @return array<string, string[]>
     */
    private function diffIssues(array $before, array $after): array
    {
        $new = [];
        foreach ($after as $path => $messages) {
            $remaining = array_count_values($before[$path] ?? []);
            foreach ($messages as $message) {
                if (!empty($remaining[$message])) {
                    $remaining[$message]--;
                    continue;
                }
                $new[$path][] = $message;
            }
        }
        return $new;
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** The PHP command line binary. Under Apache PHP_BINARY is not the CLI, so look next to php.ini (XAMPP). */
    private static function detectPhp(): string
    {
        if (PHP_BINARY !== '' && preg_match('/^php(-cli)?(\.exe)?$/i', basename(PHP_BINARY))) {
            return PHP_BINARY;
        }
        $ini = php_ini_loaded_file();
        foreach (['php.exe', 'php'] as $name) {
            if ($ini && is_file(dirname($ini) . '/' . $name)) {
                return dirname($ini) . '/' . $name;
            }
        }
        return 'php';
    }
}
