<?php

/**
 * The brain's central mirror of the REX repositories, for the code tools (phase 5).
 *
 * Usage:
 *   php bin/code.php mirror                        clone the configured repositories that are not cloned yet (code.repos)
 *   php bin/code.php fetch                         fetch every repository from its origin (cron, every 5 minutes)
 *   php bin/code.php status                        each repository, its base branch and when it was last fetched
 *   php bin/code.php search <repo> "<text>"        try a search on the base branch
 *   php bin/code.php changes <TICKET-123>          try find_code_changes
 *   php bin/code.php checks <repo> <branch|commit> try run_code_checks
 *
 * The mirror is read only for Ask REX. Git uses this machine's credentials for the clone and fetch (an SSH key or a
 * read-only access token in the URL's credential helper); they are never shown.
 */

require __DIR__ . '/../vendor/autoload.php';

use AskRex\Code\CodeChecks;
use AskRex\Code\CodeMirror;
use AskRex\Support\Config;

$config = Config::load(__DIR__ . '/../config.php');
$mirror = new CodeMirror($config);
$command = $argv[1] ?? '';

/** @param array<string, string|null> $lines */
function show(array $lines): void
{
    foreach ($lines as $name => $value) {
        echo str_pad((string) $name, 16) . ($value ?? 'never') . "\n";
    }
}

try {
    switch ($command) {
        case 'mirror':
            show($mirror->mirror());
            break;
        case 'fetch':
            show($mirror->fetch());
            break;
        case 'status':
            if (empty($mirror->names())) {
                echo "No repository is cloned yet: set code.repos and run php bin/code.php mirror.\n";
                break;
            }
            foreach ($mirror->lastFetched() as $repo => $time) {
                echo str_pad($repo, 16) . str_pad($mirror->baseRef($repo), 32) . 'last fetched ' . ($time ?? 'never') . "\n";
            }
            break;
        case 'search':
            echo implode("\n", $mirror->search((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''), null, 20)) . "\n";
            break;
        case 'changes':
            foreach ($mirror->findChanges(strtoupper((string) ($argv[2] ?? ''))) as $change) {
                echo "{$change['repo']} " . ($change['branch'] ?: '(no branch)') . ' merged into: '
                    . (implode(', ', $change['merged_into']) ?: 'no') . ', ' . count($change['commits']) . " commit(s)\n";
            }
            break;
        case 'checks':
            $result = (new CodeChecks($mirror, $config))->run((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
            echo $result['summary'] . "\n";
            foreach ($result['files'] as $file) {
                echo "  {$file['file']}: syntax {$file['syntax']}, " . count($file['new_psr12_errors']) . ' new PSR-12, '
                    . count($file['new_phpstan_errors']) . " new PHPStan\n";
            }
            break;
        default:
            echo "Usage: php bin/code.php mirror | fetch | status | search <repo> \"<text>\" | changes <TICKET-123> | checks <repo> <ref>\n";
            exit(2);
    }
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
