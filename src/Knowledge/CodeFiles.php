<?php

namespace AskRex\Knowledge;

/**
 * Which files each ticket's commits changed, from read-only local git checkouts of the REX repositories (config
 * knowledge.code_repos), for tagging tickets by module. The same rules as ticketFiles() in REX's Qa\CodeRepos. Git runs
 * through proc_open with an argument array (no shell); output goes to a temporary file, because pipes block on Windows.
 */
class CodeFiles
{
    /** @var array<string, string> repository name (backoffice, shared-library, app_api, web_app) => checkout path */
    private array $repos;

    /**
     * @param array<string, string> $repos
     */
    public function __construct(array $repos)
    {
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
