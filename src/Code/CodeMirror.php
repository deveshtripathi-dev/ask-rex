<?php

namespace AskRex\Code;

use AskRex\Support\Config;
use AskRex\Support\Process;

/**
 * The brain's central mirror of the REX repositories (config code.repos), for the code tools (phase 5): read only, the
 * same rules as REX's Qa\CodeRepos, which read a checkout on each REX server. Source code never comes from a client
 * server: bin/code.php mirror clones each repository once (git clone --mirror), and bin/code.php fetch (cron, every
 * few minutes) keeps it current. A plain checkout works as well (local development).
 *
 * Git runs through proc_open with an argument array, so no shell is involved and branch names or search text cannot be
 * interpreted as commands. Secrets (config*.inc.php, .env, keys) and dependencies are never read or shown.
 *
 * Tickets map to code by convention: branch rbr/<number> (any case, optional suffix such as rbr/9478SpeedUp) and commit
 * messages starting with the ticket key. base_branch (development_features) is where code is searched and read by
 * default; merge_branches (e.g. testing) are branches tickets are merged into first.
 */
class CodeMirror
{
    private const TIMEOUT = 90;
    private const FETCH_TIMEOUT = 300;
    /** Files never shown to the model. */
    private const HIDDEN = '#(^|/)(config[^/]*\.inc\.php|\.env[^/]*|.*\.(pem|key|p12|keystore))$|(^|/)(vendor|node_modules)/#i';
    private const EXCLUDES = [':(exclude)vendor', ':(exclude)node_modules', ':(exclude)**/config*.inc.php', ':(exclude)*.min.js',
        ':(exclude)*.min.css', ':(exclude)*.map'];

    /** @var array<string, array{path: string, url: string}> name => mirror path and the URL it is cloned from */
    private array $configured = [];
    private string $base;
    /** @var string[] */
    private array $mergeBranches;
    private bool $fetchOnRequest;
    private int $staleMinutes;
    private bool $fetched = false;
    /** @var array<string, string> repo => time of its last fetch, for repos not fetched recently */
    private array $staleRepos = [];
    /** @var array<string, string> */
    private array $baseRefs = [];

    public function __construct(Config $config)
    {
        $dir = rtrim((string) ($config->get('code.mirror_dir') ?: dirname(__DIR__, 2) . '/storage/code'), '/\\');
        foreach ((array) ($config->get('code.repos') ?: []) as $name => $repo) {
            $repo = is_array($repo) ? $repo : ['path' => (string) $repo];
            if (!preg_match('/^[a-z0-9_-]{1,40}$/i', (string) $name)) {
                continue;
            }
            $this->configured[(string) $name] = [
                'path' => rtrim(str_replace('\\', '/', (string) (($repo['path'] ?? '') ?: "$dir/$name.git")), '/'),
                'url' => (string) ($repo['url'] ?? ''),
            ];
        }
        $this->base = (string) ($config->get('code.base_branch') ?: 'development_features');
        $merge = array_map('strval', (array) ($config->get('code.merge_branches') ?: []));
        $this->mergeBranches = array_values(array_diff(array_filter($merge), [$this->base]));
        $this->fetchOnRequest = $config->get('code.fetch_on_request') === true;
        $this->staleMinutes = (int) ($config->get('code.stale_minutes') ?: 60);
    }

    /** @return string[] repositories that are cloned */
    public function names(): array
    {
        return array_keys(array_filter($this->configured, function (array $repo) {
            return self::gitDir($repo['path']) !== null;
        }));
    }

    public function path(string $repo): string
    {
        $this->assertRepo($repo);
        return $this->configured[$repo]['path'];
    }

    /**
     * Clones the configured repositories that are not cloned yet (bin/code.php mirror).
     *
     * @return array<string, string> repo => outcome
     */
    public function mirror(): array
    {
        $outcome = [];
        foreach ($this->configured as $name => $repo) {
            if (self::gitDir($repo['path']) !== null) {
                $outcome[$name] = 'already cloned';
                continue;
            }
            if ($repo['url'] === '') {
                $outcome[$name] = 'no url configured';
                continue;
            }
            @mkdir(dirname($repo['path']), 0775, true);
            [$code, , $err] = Process::run(['git', 'clone', '--mirror', '--quiet', $repo['url'], $repo['path']], dirname($repo['path']), 1800);
            $outcome[$name] = $code === 0 ? 'cloned' : 'clone failed: ' . trim(self::redact($err));
        }
        return $outcome;
    }

    /**
     * Fetches every repository from its origin (bin/code.php fetch, on a cron), so the tools never wait for a fetch.
     *
     * @return array<string, string> repo => outcome
     */
    public function fetch(): array
    {
        $outcome = [];
        foreach ($this->names() as $repo) {
            [$code, , $err] = $this->run($repo, ['fetch', '--quiet', '--prune', 'origin'], self::FETCH_TIMEOUT);
            $outcome[$repo] = $code === 0 ? 'fetched' : 'fetch failed: ' . trim(self::redact($err));
        }
        return $outcome;
    }

    /**
     * When each repository was last fetched.
     *
     * @return array<string, string|null> repo => Y-m-d H:i, or null when never
     */
    public function lastFetched(): array
    {
        $times = [];
        foreach ($this->names() as $repo) {
            $file = self::gitDir($this->path($repo)) . '/FETCH_HEAD';
            $times[$repo] = is_file($file) ? date('Y-m-d H:i', (int) filemtime($file)) : null;
        }
        return $times;
    }

    public function baseRef(string $repo): string
    {
        if (!isset($this->baseRefs[$repo])) {
            $this->baseRefs[$repo] = $this->branchRef($repo, $this->base);
        }
        return $this->baseRefs[$repo];
    }

    /**
     * Which of the base and merge branches (e.g. testing) already contain the branch, base first.
     *
     * @return string[]
     */
    public function mergedInto(string $repo, string $branch): array
    {
        $into = [];
        foreach (array_merge([$this->base], $this->mergeBranches) as $target) {
            $ref = $this->branchRef($repo, $target);
            if ($this->tryGit($repo, ['merge-base', '--is-ancestor', $branch, $ref]) !== null) {
                $into[] = $ref;
            }
        }
        return $into;
    }

    /**
     * Branches and commits for a ticket in every repository.
     *
     * @return array<int, array{repo: string, branch: string, base: string, merged: bool, merged_into: string[], commits: string[], files: string}>
     */
    public function findChanges(string $ticket): array
    {
        $this->fetchIfDue();
        [$project, $number] = explode('-', $ticket, 2);
        $found = [];
        foreach ($this->names() as $repo) {
            $base = $this->baseRef($repo);
            $branches = $this->ticketBranches($repo, $project, $number);
            foreach ($branches as $branch) {
                $anchor = $this->anchor($repo, $branch);
                $mergedInto = $this->mergedInto($repo, $branch);
                $found[] = [
                    'repo' => $repo,
                    'branch' => $branch,
                    'base' => $base,
                    'merged' => !empty($mergedInto),
                    'merged_into' => $mergedInto,
                    'commits' => $this->lines($this->git($repo, ['log', '--format=%h %ad %an: %s', '--date=short', '-n', '30',
                        $anchor . '..' . $branch, '--no-merges'])),
                    'files' => trim($this->git($repo, ['diff', '--stat=200', $anchor . '...' . $branch])),
                ];
            }
            // Commits that mention the ticket but are not on a ticket branch (e.g. committed directly).
            $commits = $this->lines($this->git($repo, ['log', '--all', '-i', '-E', '--grep=' . $ticket . '([^0-9]|$)',
                '--format=%h %ad %an: %s', '--date=short', '-n', '20', '--no-merges']));
            if (!empty($commits) && empty($branches)) {
                $found[] = ['repo' => $repo, 'branch' => '', 'base' => $base, 'merged' => true, 'merged_into' => [], 'commits' => $commits, 'files' => ''];
            }
        }
        return $found;
    }

    /** Diff of a ticket branch against the base (what the branch adds), or of one commit. */
    public function diff(string $repo, string $branchOrCommit, ?string $path = null): string
    {
        $ref = $this->ref($repo, $branchOrCommit);
        $args = self::isCommit($branchOrCommit) ? ['show', '--format=%h %an %ad%n%s%n', '--date=short', $ref]
            : ['diff', $this->anchor($repo, $ref) . '...' . $ref];
        return $this->git($repo, array_merge($args, ['--', $path !== null ? $this->safePath($path) : '.'], self::EXCLUDES));
    }

    /**
     * Files changed by a branch (or commit): status letter and path.
     *
     * @return array<int, array{status: string, path: string}>
     */
    public function changedFiles(string $repo, string $branchOrCommit): array
    {
        $ref = $this->ref($repo, $branchOrCommit);
        $output = self::isCommit($branchOrCommit)
            ? $this->git($repo, ['show', '--name-status', '--format=', $ref])
            : $this->git($repo, ['diff', '--name-status', $this->anchor($repo, $ref) . '...' . $ref]);
        $files = [];
        foreach ($this->lines($output) as $line) {
            $parts = preg_split('/\t+/', $line) ?: [];
            $path = (string) end($parts);
            if (!preg_match(self::HIDDEN, $path)) {
                $files[] = ['status' => substr((string) $parts[0], 0, 1), 'path' => $path];
            }
        }
        return $files;
    }

    /** File content at a ref (branch, commit or the base branch), or null if it does not exist there. */
    public function show(string $repo, string $ref, string $path): ?string
    {
        return $this->tryGit($repo, ['show', $this->ref($repo, $ref) . ':' . $this->safePath($path)]);
    }

    /**
     * Fixed-string search in the code at a ref (default: the base branch).
     *
     * @return string[] "path:line: text" lines
     */
    public function search(string $repo, string $text, ?string $ref = null, int $limit = 80): array
    {
        $ref = $ref !== null && $ref !== '' ? $this->ref($repo, $ref) : $this->baseRef($repo);
        // git grep exits 1 when nothing matches: that is an empty result, not an error.
        $output = $this->tryGit($repo, array_merge(['grep', '-n', '-I', '-F', '-i', '-e', $text, $ref, '--', '.'], self::EXCLUDES)) ?? '';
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
     * Where a branch's own changes start. For an unmerged branch that is the base branch. A merged branch is already
     * part of the branch it was merged into (the base, else a merge branch such as testing), so it is that branch just
     * before the merge that first brought the branch in; diffing from there shows exactly the ticket's change. That
     * merge is found by ancestry, not by message, because branches are sometimes merged through another branch.
     */
    public function anchor(string $repo, string $branch): string
    {
        $into = $this->mergedInto($repo, $branch);
        if (empty($into)) {
            return $this->baseRef($repo);
        }
        $merges = $this->lines($this->git($repo, ['rev-list', '--first-parent', '--merges', '--ancestry-path', '--reverse', $branch . '..' . $into[0]]));
        return empty($merges) ? $into[0] : $merges[0] . '^1';
    }

    /**
     * Repositories whose last fetch is older than code.stale_minutes, with that time: the answer says they may be behind.
     *
     * @return array<string, string>
     */
    public function staleRepos(): array
    {
        foreach ($this->lastFetched() as $repo => $time) {
            if ($time === null || strtotime($time) < time() - $this->staleMinutes * 60) {
                $this->staleRepos[$repo] = $time ?? 'never';
            }
        }
        return $this->staleRepos;
    }

    /**
     * Runs git in a repository (also for CodeChecks, which reads files with git show).
     *
     * @param string[] $args
     * @return array{0: int, 1: string, 2: string}
     */
    private function run(string $repo, array $args, int $timeout = self::TIMEOUT): array
    {
        $this->assertRepo($repo);
        $path = $this->configured[$repo]['path'];
        // The mirror may belong to another OS user ("dubious ownership"): mark it safe for this command only.
        return Process::run(array_merge(['git', '-c', 'safe.directory=' . $path, '-c', 'core.quotepath=off'], $args), $path, $timeout);
    }

    /** origin/<branch> when it exists (a checkout: what was pushed), else the branch itself (a mirror has no origin/). */
    private function branchRef(string $repo, string $branch): string
    {
        $remote = 'origin/' . $branch;
        return $this->tryGit($repo, ['rev-parse', '--verify', '-q', $remote]) !== null ? $remote : $branch;
    }

    /**
     * Branch names for a ticket number: rbr/9610, RBR/9610, rbr/9610SpeedUp ... (remote names preferred).
     *
     * @return string[]
     */
    private function ticketBranches(string $repo, string $project, string $number): array
    {
        $branches = [];
        foreach ($this->lines($this->git($repo, ['branch', '-a', '--format=%(refname:short)'])) as $name) {
            if (!preg_match('#(^|/)' . preg_quote($project, '#') . '/' . preg_quote($number, '#') . '(\D[^/]*)?$#i', $name)) {
                continue;
            }
            $short = (string) preg_replace('#^origin/#', '', $name);
            if (!isset($branches[$short]) || strpos($name, 'origin/') === 0) {
                $branches[$short] = $name;
            }
        }
        return array_values($branches);
    }

    /** Fetches during a request only when code.fetch_on_request is on (no cron), at most every 10 minutes. */
    private function fetchIfDue(): void
    {
        if (!$this->fetchOnRequest || $this->fetched) {
            return;
        }
        $this->fetched = true;
        foreach ($this->lastFetched() as $repo => $time) {
            if ($time === null || strtotime($time) < time() - 600) {
                $this->run($repo, ['fetch', '--quiet', '--prune', 'origin'], self::FETCH_TIMEOUT);
            }
        }
    }

    /** Validates a ref given by the model: a branch, remote branch or commit hash of this repository. */
    private function ref(string $repo, string $ref): string
    {
        if (!preg_match('#^[A-Za-z0-9._/\-]{1,200}([\^~][0-9]{0,3})?$#', $ref) || strpos($ref, '..') !== false || $ref[0] === '-') {
            throw new \InvalidArgumentException("Invalid branch or commit: $ref");
        }
        if ($this->tryGit($repo, ['rev-parse', '--verify', '-q', $ref . '^{commit}']) === null) {
            throw new \InvalidArgumentException("Branch or commit $ref not found in $repo.");
        }
        return $ref;
    }

    private function safePath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if ($path === '' || strpos($path, '..') !== false || $path[0] === '-' || preg_match(self::HIDDEN, $path)) {
            throw new \InvalidArgumentException("This path cannot be read: $path");
        }
        return $path;
    }

    private static function isCommit(string $ref): bool
    {
        return (bool) preg_match('/^[0-9a-f]{7,40}$/i', $ref);
    }

    /** The git directory of a checkout (.git) or of a mirror (the folder itself), or null when it is not a repository. */
    private static function gitDir(string $path): ?string
    {
        if (is_dir($path . '/.git')) {
            return $path . '/.git';
        }
        return is_file($path . '/HEAD') && is_dir($path . '/objects') ? $path : null;
    }

    /** Git error text without credentials that may be part of a URL. */
    private static function redact(string $text): string
    {
        return (string) preg_replace('#(https?://)[^/@\s]+@#i', '$1***@', $text);
    }

    /** @return string[] */
    private function lines(string $output): array
    {
        return array_values(array_filter(array_map('rtrim', explode("\n", $output)), function ($line) {
            return $line !== '';
        }));
    }

    private function assertRepo(string $repo): void
    {
        if (!isset($this->configured[$repo]) || self::gitDir($this->configured[$repo]['path']) === null) {
            throw new \InvalidArgumentException('Unknown repository; use one of: ' . implode(', ', $this->names()) . '.');
        }
    }

    /** @param string[] $args */
    private function git(string $repo, array $args): string
    {
        $output = $this->tryGit($repo, $args);
        if ($output === null) {
            throw new \InvalidArgumentException('git ' . $args[0] . " failed in $repo.");
        }
        return $output;
    }

    /**
     * Runs git and returns stdout, or null when git exits with an error.
     *
     * @param string[] $args
     */
    private function tryGit(string $repo, array $args): ?string
    {
        [$code, $stdout] = $this->run($repo, $args);
        return $code === 0 ? $stdout : null;
    }
}
