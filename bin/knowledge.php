<?php

/**
 * The brain's knowledge base (phase 2).
 *
 * Usage:
 *   php bin/knowledge.php import <path to a REX config.inc.php>   copy tickets, modules and approved summaries from that REX database once
 *   php bin/knowledge.php schema [<path to a REX config.inc.php>]  snapshot that database's table, column and right names (no data); no path: show the snapshot's date
 *   php bin/knowledge.php sync [--seconds=1800]                  copy new and changed finished Jira tickets (nightly, before index; 0 = no time limit)
 *   php bin/knowledge.php tag                                     link new and changed tickets to modules (nightly, after sync)
 *   php bin/knowledge.php index [--limit=N]                       embed new and changed tickets (nightly; the first run takes hours on a CPU)
 *   php bin/knowledge.php summaries list                          modules with their approved summary, open draft and whether a rebuild is due
 *   php bin/knowledge.php summaries show <id|module> [--diff]     a summary (a module: its open draft, else the approved one) with the check notes
 *   php bin/knowledge.php summaries build <module> | --due [--limit=N]   write and check drafts with the AI (nightly: --due, after tag)
 *   php bin/knowledge.php summaries approve <id> [--file=edited.md] | reject <id> "<reason>"
 *   php bin/knowledge.php search "<query>" [--mode=hybrid|keyword|vector] [--kind=bug] [--module=locations] [--old] [--limit=5]
 *   php bin/knowledge.php stats
 *
 * The REX config is only read for its db section (the password is never printed). Use a read-only REX login.
 */

require __DIR__ . '/../vendor/autoload.php';

use AskRex\Engine\ConversationStore;
use AskRex\Engine\Models;
use AskRex\Engine\Pricing;
use AskRex\Knowledge\CodeFacts;
use AskRex\Knowledge\JiraSync;
use AskRex\Knowledge\KnowledgeImport;
use AskRex\Knowledge\KnowledgeIndex;
use AskRex\Knowledge\KnowledgeSearch;
use AskRex\Knowledge\KnowledgeSettings;
use AskRex\Knowledge\ModuleSummaries;
use AskRex\Knowledge\ModuleTagger;
use AskRex\Knowledge\RexSchema;
use AskRex\Knowledge\SummaryBuilder;
use AskRex\Support\Config;
use AskRex\Support\Database;
use Illuminate\Database\Capsule\Manager as DB;

$config = Config::load(__DIR__ . '/../config.php');
Database::connect($config);
$settings = new KnowledgeSettings($config);
$options = [];
$arguments = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $arg, $m)) {
        $options[$m[1]] = $m[2] ?? true;
    } else {
        $arguments[] = $arg;
    }
}

switch ($argv[1] ?? '') {
    case 'import':
        $file = $arguments[0] ?? '';
        $rexConfig = is_file($file) ? include $file : null;
        if (!is_array($rexConfig) || !is_array($rexConfig['db'] ?? null)) {
            fwrite(STDERR, "Give the path of a REX config.inc.php with a db section.\n");
            exit(1);
        }
        $result = KnowledgeImport::fromRexConfig($rexConfig['db'])->run();
        echo "Imported {$result['tickets']} tickets, {$result['modules']} module links, {$result['summaries']} new approved summaries.\n";
        break;

    case 'schema':
        $schema = new RexSchema();
        $file = $arguments[0] ?? '';
        if ($file === '') {
            $taken = $schema->takenAt();
            echo $taken === null
                ? "No schema snapshot yet: php bin/knowledge.php schema <REX config.inc.php>\n"
                : 'Schema snapshot of ' . $taken . ' UTC: ' . count($schema->tables()) . " tables.\n";
            break;
        }
        $rexConfig = is_file($file) ? include $file : null;
        if (!is_array($rexConfig) || !is_array($rexConfig['db'] ?? null)) {
            fwrite(STDERR, "Give the path of a REX config.inc.php with a db section.\n");
            exit(1);
        }
        $result = $schema->snapshot(RexSchema::connect($rexConfig));
        echo "Schema snapshot: {$result['tables']} tables, {$result['columns']} columns, {$result['rights']} rights.\n";
        break;

    case 'sync':
        $jira = $settings->jira();
        if ($jira === null) {
            fwrite(STDERR, "Set knowledge.jira_base_url and the Jira account (knowledge.jira.* or ASKREX_JIRA_EMAIL and ASKREX_JIRA_API_TOKEN).\n");
            exit(1);
        }
        $started = microtime(true);
        $result = (new JiraSync($jira, $settings))->run((int) ($options['seconds'] ?? 1800), function (string $line) use ($started) {
            echo gmdate('H:i:s') . ' ' . $line . ' (' . round(microtime(true) - $started) . "s)\n";
        });
        echo "Saved {$result['saved']} tickets ({$result['new']} new), {$result['linked']} newer-ticket notes changed, "
            . round(microtime(true) - $started) . 's' . ($result['finished'] ? '' : '; time is up, the next run continues') . ".\n";
        break;

    case 'tag':
        $started = microtime(true);
        $code = $settings->codeFiles();
        $result = (new ModuleTagger($settings->projects()))->tagPending($code);
        echo "Tagged {$result['tickets']} tickets: {$result['code']} by code, {$result['text']} by text, {$result['link']} by links, "
            . "{$result['none']} without a module" . ($code === null ? ' (no knowledge.code_repos: no code tags)' : '')
            . ', ' . round(microtime(true) - $started) . "s.\n";
        break;

    case 'index':
        $embeddings = $settings->embeddings();
        if ($embeddings === null) {
            fwrite(STDERR, "No embedding model set (knowledge.embeddings.model).\n");
            exit(1);
        }
        $started = microtime(true);
        $result = (new KnowledgeIndex($embeddings))->run((int) ($options['limit'] ?? 0), function (string $line) use ($started) {
            echo gmdate('H:i:s') . ' ' . $line . ' (' . round(microtime(true) - $started) . "s)\n";
        });
        echo "Embedded {$result['embedded']} tickets ({$result['chunks']} chunks), {$result['unchanged']} unchanged, "
            . "{$result['removed']} stale chunks removed, " . round(microtime(true) - $started) . "s.\n";
        break;

    case 'search':
        $started = microtime(true);
        $rows = (new KnowledgeSearch($settings, $settings->embeddings()))->search(
            (string) ($arguments[0] ?? ''),
            isset($options['kind']) ? (string) $options['kind'] : null,
            isset($options['module']) ? (string) $options['module'] : null,
            isset($options['old']),
            (int) ($options['limit'] ?? 5),
            (string) ($options['mode'] ?? 'hybrid')
        );
        foreach ($rows as $i => $row) {
            printf("%d. %-10s %-15s %5s  %s\n", $i + 1, $row['jira_key'], $row['found_by'], $row['similarity'] ?? '', mb_substr($row['title'], 0, 90));
        }
        printf("%d results, %.2fs\n", count($rows), microtime(true) - $started);
        break;

    case 'summaries':
        $summaries = new ModuleSummaries($settings);
        $action = $arguments[0] ?? 'list';
        $target = $arguments[1] ?? '';
        if ($action === 'list') {
            printf("%-22s %7s  %-24s %-28s %s\n", 'Module', 'Tickets', 'Approved', 'Open draft', 'Due');
            foreach ($summaries->overview() as $row) {
                $approved = $row['approved'] === null ? '-' : 'v' . $row['approved']['version'] . ' ' . substr((string) $row['approved']['created_at'], 0, 10)
                    . ($row['approved']['auto_approved'] ? ' auto' : '');
                $draft = $row['draft'] === null ? '-' : '#' . $row['draft']['id'] . ' ' . ($row['draft']['check_status'] ?? 'unchecked');
                printf("%-22s %7d  %-24s %-28s %s\n", $row['key'], $row['tickets'], $approved, $draft, $row['needs_rebuild'] ? 'yes' : '');
            }
            break;
        }
        if ($action === 'show') {
            $row = ctype_digit($target) ? $summaries->find((int) $target) : ($summaries->draft($target) ?? $summaries->approved($target));
            if ($row === null) {
                fwrite(STDERR, "No summary $target. Give a summary id or a module key (php bin/knowledge.php summaries list).\n");
                exit(1);
            }
            echo "#{$row['id']} {$row['module_key']} v{$row['version']} {$row['status']}, check {$row['check_status']}, model {$row['model']}, "
                . "written {$row['created_at']} UTC from {$row['built_from']}\n\n";
            $approved = $row['status'] === 'draft' ? $summaries->approved((string) $row['module_key']) : null;
            if (isset($options['diff']) && $approved !== null) {
                foreach (ModuleSummaries::diff((string) $approved['summary'], (string) $row['summary']) as [$type, $line]) {
                    echo ['same' => '  ', 'added' => '+ ', 'removed' => '- '][$type] . $line . "\n";
                }
            } else {
                echo $row['summary'] . "\n";
            }
            foreach ((array) json_decode((string) $row['check_notes'], true) as $kind => $notes) {
                foreach ((array) $notes as $note) {
                    echo "\n[$kind] $note";
                }
            }
            echo $row['review_note'] ? "\n\nReview note: {$row['review_note']}\n" : "\n";
            break;
        }
        if ($action === 'build') {
            $provider = Models::provider($config);
            if ($provider === null) {
                fwrite(STDERR, "No AI provider is set (ai.provider and its key).\n");
                exit(1);
            }
            $modules = isset($options['due']) ? array_slice($summaries->modulesToRebuild(), 0, (int) ($options['limit'] ?? $settings->summariesPerNight())) : [$target];
            $code = $settings->codeFiles();
            $builder = new SummaryBuilder(
                Models::client($config, $provider),
                new ConversationStore('brain', new Pricing($config)),
                $code === null ? null : new CodeFacts($code, new RexSchema()),
                $settings
            );
            if ($code !== null && (new RexSchema())->takenAt() === null) {
                echo "Warning: no schema snapshot (bin/knowledge.php schema): database names count as missing, drafts will be flagged.\n";
            }
            $failed = 0;
            foreach ($modules as $module) {
                $started = microtime(true);
                try {
                    $row = $summaries->find($builder->build((string) $module, $provider));
                    echo "$module: #{$row['id']} v{$row['version']} {$row['status']} (check {$row['check_status']}), " . round(microtime(true) - $started) . "s\n";
                } catch (\Throwable $e) {
                    $failed++;
                    echo "$module: failed: " . $e->getMessage() . "\n";
                }
            }
            echo count($modules) === 0 ? "No module is due.\n" : '';
            exit($failed > 0 ? 1 : 0);
        }
        if ($action === 'approve' || $action === 'reject') {
            if (!ctype_digit($target)) {
                fwrite(STDERR, "Give the draft id (php bin/knowledge.php summaries list).\n");
                exit(1);
            }
            try {
                if ($action === 'approve') {
                    $file = (string) ($options['file'] ?? '');
                    if ($file !== '' && !is_file($file)) {
                        fwrite(STDERR, "File $file not found.\n");
                        exit(1);
                    }
                    // User 0: reviewed on the brain's command line, not by a REX user.
                    $summaries->approve((int) $target, 0, $file === '' ? null : (string) file_get_contents($file));
                } else {
                    $note = trim((string) ($arguments[2] ?? ''));
                    if ($note === '') {
                        fwrite(STDERR, "Give the reason: summaries reject <id> \"<reason>\".\n");
                        exit(1);
                    }
                    $summaries->reject((int) $target, 0, $note);
                }
            } catch (\InvalidArgumentException $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(1);
            }
            echo "Summary #$target " . ($action === 'approve' ? 'approved' : 'rejected') . ".\n";
            break;
        }
        fwrite(STDERR, "Usage: summaries list | show <id|module> [--diff] | build <module> | build --due [--limit=N] | approve <id> [--file=edited.md] | reject <id> \"<reason>\"\n");
        exit(1);

    case 'stats':
        echo 'Tickets: ' . DB::table('ai_knowledge')->count() . ', hidden ' . DB::table('ai_knowledge')->where('hidden', 1)->count() . "\n";
        echo 'Module links: ' . DB::table('ai_knowledge_modules')->count() . ', approved summaries '
            . DB::table('ai_module_summaries')->where('status', 'approved')->count() . "\n";
        foreach (DB::select('SELECT model, dimensions, COUNT(*) AS chunks, COUNT(DISTINCT jira_key) AS tickets FROM ai_knowledge_chunks GROUP BY model, dimensions') as $row) {
            echo "Chunks: {$row->chunks} of {$row->tickets} tickets ({$row->model}, {$row->dimensions} dimensions)\n";
        }
        break;

    default:
        fwrite(STDERR, "Usage: php bin/knowledge.php import <rex config.inc.php> | schema [<rex config.inc.php>] | sync [--seconds=N] | tag | summaries ... | index [--limit=N] | search \"<query>\" [--mode=...] | stats\n");
        exit(1);
}
