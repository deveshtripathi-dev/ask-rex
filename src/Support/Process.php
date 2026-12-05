<?php

namespace AskRex\Support;

/**
 * Runs programs without a shell (proc_open with an argument array), with a timeout, as REX's Qa\Process. Output goes to
 * temporary files rather than pipes, because pipes cannot be read without blocking on Windows. Git never prompts for
 * credentials (it fails instead), so a fetch cannot hang.
 */
class Process
{
    private const MAX_OUTPUT = 4000000;

    /**
     * @param string[] $command program and arguments
     * @return array{0: int, 1: string, 2: string} exit code (-1 on timeout or start failure), stdout, stderr
     */
    public static function run(array $command, string $cwd, int $timeoutSeconds): array
    {
        return self::runAll([[$command, $cwd]], $timeoutSeconds)[0];
    }

    /**
     * Runs several programs at the same time and waits for all of them.
     *
     * @param array<int, array{0: string[], 1: string}> $jobs command and working directory per job
     * @return array<int, array{0: int, 1: string, 2: string}> results in the same order
     */
    public static function runAll(array $jobs, int $timeoutSeconds): array
    {
        $env = array_merge(getenv(), ['GIT_TERMINAL_PROMPT' => '0', 'GCM_INTERACTIVE' => 'never', 'LC_ALL' => 'C']);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $running = [];
        $results = [];
        foreach ($jobs as $i => [$command, $cwd]) {
            $out = (string) tempnam(sys_get_temp_dir(), 'askout');
            $err = (string) tempnam(sys_get_temp_dir(), 'askerr');
            $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, $cwd, $env);
            if (!is_resource($process)) {
                $results[$i] = [-1, '', 'Could not start ' . $command[0]];
                @unlink($out);
                @unlink($err);
                continue;
            }
            $running[$i] = [$process, $out, $err];
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $codes = [];
        while (!empty(array_diff_key($running, $codes))) {
            foreach ($running as $i => [$process]) {
                if (isset($codes[$i])) {
                    continue;
                }
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $codes[$i] = (int) $status['exitcode'];
                } elseif (microtime(true) > $deadline) {
                    proc_terminate($process);
                    $codes[$i] = -1;
                }
            }
            usleep(20000);
        }

        foreach ($running as $i => [$process, $out, $err]) {
            proc_close($process);
            $stdout = (string) file_get_contents($out, false, null, 0, self::MAX_OUTPUT);
            $stderr = (string) file_get_contents($err, false, null, 0, 20000);
            @unlink($out);
            @unlink($err);
            $results[$i] = [$codes[$i], $stdout, $codes[$i] === -1 ? $stderr . "\n(stopped: timeout)" : $stderr];
        }
        ksort($results);
        return $results;
    }
}
