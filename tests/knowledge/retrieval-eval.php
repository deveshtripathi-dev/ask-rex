<?php

/**
 * Retrieval test of the knowledge search (phase 2 exit: hybrid at least as good as today's keyword search).
 * Known-item test: for random built tickets the AI model writes the question a user would ask (in everyday words, not
 * the ticket's title); a search is good when it finds that ticket.
 *
 * Usage (from the ask-rex folder):
 *   php tests/knowledge/retrieval-eval.php make [--count=40]   writes tests/knowledge/questions.json (uses the configured AI model)
 *   php tests/knowledge/retrieval-eval.php run                 hit@1, found in top 5, MRR@10 per mode (keyword, vector, hybrid)
 */

require __DIR__ . '/../../vendor/autoload.php';

use AskRex\Engine\Models;
use AskRex\Knowledge\KnowledgeSearch;
use AskRex\Knowledge\KnowledgeSettings;
use AskRex\Support\Config;
use AskRex\Support\Database;
use Illuminate\Database\Capsule\Manager as DB;

const QUESTIONS = __DIR__ . '/questions.json';

$config = Config::load(__DIR__ . '/../../config.php');
Database::connect($config);
$settings = new KnowledgeSettings($config);
$count = 40;
foreach ($argv as $arg) {
    if (preg_match('/^--count=(\d+)$/', $arg, $m)) {
        $count = (int) $m[1];
    }
}

if (($argv[1] ?? '') === 'make') {
    $provider = (string) Models::provider($config);
    $client = Models::client($config, $provider);
    // Spread over the kinds people ask about: features and support answers most, bugs and reviews less.
    $perKind = ['feature' => (int) ceil($count * 0.4), 'support' => (int) ceil($count * 0.3), 'bug' => (int) ceil($count * 0.2),
        'review' => (int) ceil($count * 0.1)];
    $questions = [];
    foreach ($perKind as $kind => $n) {
        $tickets = DB::table('ai_knowledge')->where('kind', $kind)->where('hidden', 0)
            ->where(function ($q) use ($settings) {
                $q->whereNull('resolution')->orWhereIn('resolution', $settings->resolutions());
            })
            ->whereRaw('jira_updated_at >= UTC_TIMESTAMP() - INTERVAL ' . $settings->maxAgeYears() . ' YEAR')
            ->whereRaw('CHAR_LENGTH(content) > 400')->inRandomOrder()->limit($n)->get(['jira_key', 'title', 'content']);
        foreach ($tickets as $ticket) {
            $prompt = "Below is a finished Jira ticket of REX (a retail field-work platform: backoffice and field app).\n"
                . 'Write ONE question that a REX user, support person or tester would type into the help chat, whose answer is in this '
                . 'ticket. Use everyday words as a user would; do NOT copy the ticket title or its rare terms; no ticket number. '
                . "Reply with the question only.\n\nTitle: {$ticket->title}\n\n" . mb_substr((string) $ticket->content, 0, 3000);
            try {
                $response = $client->createMessage([], [], [['role' => 'user', 'content' => [['type' => 'text', 'text' => $prompt]]]], false);
            } catch (\Throwable $e) {
                fwrite(STDERR, "{$ticket->jira_key}: " . $e->getMessage() . "\n");
                continue;
            }
            $text = '';
            foreach ($response->content as $block) {
                $text .= is_object($block) && ($block->type ?? '') === 'text' ? $block->text : (is_array($block) && ($block['type'] ?? '') === 'text' ? $block['text'] : '');
            }
            $question = trim(strtok(trim($text), "\n") ?: '', " \"'");
            if ($question !== '') {
                $questions[] = ['ticket' => $ticket->jira_key, 'kind' => $kind, 'title' => $ticket->title, 'question' => $question];
                echo "{$ticket->jira_key}: $question\n";
            }
        }
    }
    file_put_contents(QUESTIONS, json_encode(['made_with' => $provider, 'questions' => $questions], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo count($questions) . " questions written.\n";
    exit(0);
}

if (($argv[1] ?? '') !== 'run' || !is_file(QUESTIONS)) {
    fwrite(STDERR, "Usage: php tests/knowledge/retrieval-eval.php make [--count=40] | run (after make)\n");
    exit(1);
}
$questions = json_decode((string) file_get_contents(QUESTIONS), true)['questions'];
$search = new KnowledgeSearch($settings, $settings->embeddings());
$totals = [];
$lines = [];
foreach ($questions as $q) {
    $line = sprintf('%-10s', $q['ticket']);
    foreach (['keyword', 'vector', 'hybrid'] as $mode) {
        $keys = array_column($search->search($q['question'], null, null, false, 10, $mode), 'jira_key');
        $rank = array_search($q['ticket'], $keys, true);
        $totals[$mode]['hit1'] = ($totals[$mode]['hit1'] ?? 0) + ($rank === 0 ? 1 : 0);
        $totals[$mode]['top5'] = ($totals[$mode]['top5'] ?? 0) + ($rank !== false && $rank < 5 ? 1 : 0);
        $totals[$mode]['mrr'] = ($totals[$mode]['mrr'] ?? 0) + ($rank === false ? 0 : 1 / ($rank + 1));
        $line .= sprintf(' %s=%-3s', $mode, $rank === false ? '-' : $rank + 1);
    }
    $lines[] = $line . '  ' . mb_substr($q['question'], 0, 80);
}
echo implode("\n", $lines) . "\n\n";
$n = count($questions);
foreach ($totals as $mode => $t) {
    printf(
        "%-8s hit@1 %2d/%d (%3d%%)  top5 %2d/%d (%3d%%)  MRR@10 %.3f\n",
        $mode,
        $t['hit1'],
        $n,
        round(100 * $t['hit1'] / $n),
        $t['top5'],
        $n,
        round(100 * $t['top5'] / $n),
        $t['mrr'] / $n
    );
}
