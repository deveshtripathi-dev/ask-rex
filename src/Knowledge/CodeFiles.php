<?php

namespace AskRex\Knowledge;

/**
 * Read-only access to local git checkouts of the REX repositories (config knowledge.code_repos): which files each
 * ticket's commits changed (module tagging) and the code at the main branch (knowledge.code_branch, default
 * development_features) for writing and checking module summaries. The same rules as REX's Qa\CodeRepos. Git runs
 * through proc_open with an argument array (no shell); output goes to a temporary file, because pipes block on Windows.
 */
class CodeFiles
{
    /** Files never read or shown (secrets, dependencies). */
    private const HIDDEN = '#(^|/)(config[^/]*\.inc\.php|\.env[^/]*|.*\.(pem|key|p12|keystore))$|(^|/)(vendor|node_modules)/#i';
    private const TIMEOUT = 90;
    /** git pathspecs that leave out dependencies, secrets and built files */
    private const EXCLUDES = [':(exclude)vendor', ':(exclude)node_modules', ':(exclude)**/config*.inc.php', ':(exclude)*.min.js', ':(exclude)*.min.css', ':(exclude)*.map'];

    /** @var array<string, string> repository name (backoffice, shared-library, app_api, web_app) => checkout path */
    private array $repos;
    private string $branch;
    /** @var array<string, string> repo => ref of the main branch */
    private array $baseRefs = [];

    /**
     * @param array<string, string> $repos
     */
    public function __construct(array $repos, string $branch = 'development_features')
    {
        $this->branch = $branch;
        $this->repos = array_filter($repos, function ($path) {
            return is_dir($path . '/.git');
        });
    }

    /** @return string[] repositories that exist */
    public function names(): array
    {
        return array_keys($this->repos);
    }

    /**
     * Files changed per ticket since a date, from one git log per repository: commits whose message starts with or
     * contains a ticket key (RBR-9516 ...), and merges of a ticket branch ("Merge branch 'rbr/9516' into ...", compared
     * with their first parent). Merges of a main branch into a ticket branch bring in others' work and are skipped.
     *
     * @param string[] $projects Jira project keys, e.g. RD, RBR, TS
     * @return array<string, string[]> ticket key => "repo/path" of changed files
     */
    public function ticketFiles(array $projects, string $since, int $timeoutSeconds = 300): array
    {
        $keyPattern = '#\b(' . implode('|', array_map(function ($project) {
            return preg_quote($project, '#');
        }, $projects)) . ')[-/ ]?(\d+)#i';
        $files = [];
        foreach ($this->repos as $repo => $path) {
            $log = $this->git($path, ['log', '--all', '-m', '--first-parent', '--name-only', '--format=%x1e%s', '--since=' . $since], $timeoutSeconds);
            if ($log === null) {
                continue;
            }
            foreach (explode("\x1e", $log) as $commit) {
                $lines = array_values(array_filter(array_map('trim', explode("\n", $commit))));
                if (empty($lines)) {
                    continue;
                }
                $subject = array_shift($lines);
                // A merge names the merged branch first: only that one is the ticket of the change.
                if (preg_match("#^Merge (?:remote-tracking )?branch '([^']+)'#i", $subject, $merge)) {
                    $subject = $merge[1];
                }
                if (!preg_match($keyPattern, $subject, $key) || count($lines) > 300) {
                    continue;
                }
                $ticket = strtoupper($key[1]) . '-' . $key[2];
                foreach ($lines as $file) {
                    $files[$ticket][$repo . '/' . $file] = true;
                }
            }
        }
        return array_map('array_keys', $files);
    }

    /**
     * All files of a repository at the main branch, without dependencies, secrets and built files.
     *
     * @return string[]
     */
    public function files(string $repo): array
    {
        if (!isset($this->repos[$repo])) {
            return [];
        }
        $output = $this->git($this->repos[$repo], ['ls-tree', '-r', '--name-only', $this->baseRef($repo), '--', '.'], self::TIMEOUT) ?? '';
        return array_values(array_filter($this->lines($output), function ($path) {
            return !preg_match(self::HIDDEN, $path) && !preg_match('#\.min\.(js|css)$|\.map$#', $path);
        }));
    }

    /**
     * Case-insensitive fixed-string search in the code at the main branch.
     *
     * @return string[] "path:line: text" lines
     */
    public function search(string $repo, string $text, int $limit = 80): array
    {
        if (!isset($this->repos[$repo]) || trim($text) === '') {
            return [];
        }
        $ref = $this->baseRef($repo);
        // git grep exits 1 when nothing matches: that is an empty result, not an error.
        $output = $this->git($this->repos[$repo], array_merge(['grep', '-n', '-I', '-F', '-i', '-e', $text, $ref, '--', '.'], self::EXCLUDES), self::TIMEOUT) ?? '';
        $result = [];
        foreach ($this->lines($output) as $line) {
            $line = substr($line, strlen($ref) + 1);
            if (!preg_match(self::HIDDEN, explode(':', $line)[0])) {
                $result[] = mb_substr($line, 0, 300);
            }
            if (count($result) >= $limit) {
                break;
            }
        }
        return $result;
    }

    /**
     * The parts of lines matching an extended regex in some files at the main branch (git grep -o).
     *
     * @param string[] $paths files of the repository, as files() returns them
     * @return string[] the matched parts
     */
    public function grepOnly(string $repo, string $pattern, array $paths, int $limit = 400): array
    {
        $paths = array_values(array_filter($paths, function ($path) {
            return $path !== '' && $path[0] !== '-' && strpos($path, '..') === false && !preg_match(self::HIDDEN, $path);
        }));
        if (!isset($this->repos[$repo]) || empty($paths)) {
            return [];
        }
        $output = $this->git($this->repos[$repo], array_merge(['grep', '-I', '-o', '-h', '-E', '-e', $pattern, $this->baseRef($repo), '--'], $paths), self::TIMEOUT) ?? '';
        return array_slice($this->lines($output), 0, $limit);
    }

    /** origin/<main branch> when it exists (what was pushed), else the local branch. */
    private function baseRef(string $repo): string
    {
        if (!isset($this->baseRefs[$repo])) {
            $remote = 'origin/' . $this->branch;
            $this->baseRefs[$repo] = $this->git($this->repos[$repo], ['rev-parse', '--verify', '-q', $remote], self::TIMEOUT) !== null ? $remote : $this->branch;
        }
        return $this->baseRefs[$repo];
    }

    /** @return string[] */
    private function lines(string $output): array
    {
        return array_values(array_filter(array_map('rtrim', explode("\n", $output)), function ($line) {
            return $line !== '';
        }));
    }

    /**
     * Runs git in a checkout; stdout, or null on an error or timeout.
     *
     * @param string[] $args
     */
    private function git(string $path, array $args, int $timeoutSeconds): ?string
    {
        // The checkout may belong to another OS user ("dubious ownership"): mark it safe for this command only.
        $command = array_merge(['git', '-c', 'safe.directory=' . str_replace('\\', '/', $path), '-c', 'core.quotepath=off'], $args);
        $out = (string) tempnam(sys_get_temp_dir(), 'askrex');
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $env = array_merge(getenv(), ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C']);
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $null, 'w']], $pipes, $path, $env);
        if (!is_resource($process)) {
            @unlink($out);
            return null;
        }
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $status = proc_get_status($process);
            if ($status['running'] && microtime(true) > $deadline) {
                proc_terminate($process);
                $status = ['running' => false, 'exitcode' => -1];
            }
            if ($status['running']) {
                usleep(20000);
            }
        } while ($status['running']);
        proc_close($process);
        $output = (string) file_get_contents($out);
        @unlink($out);
        return (int) $status['exitcode'] === 0 ? $output : null;
    }
}
