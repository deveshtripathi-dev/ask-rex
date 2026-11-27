<?php

/**
 * Golden-question runner: asks the golden questions (questions.json) to an Ask REX endpoint, saves every answer and scores
 * it against the expected facts. The same set is run against today's in-process Ask REX (baseline) and, from phase 1, against
 * the brain, so the two can be compared question by question.
 *
 * Usage:
 *   php run-golden.php ask   --base=http://localhost --channel=backoffice [--only=bo-01,bo-02] [--out=runs/x.json]
 *   php run-golden.php score --in=runs/raw.json [--out=runs/x.json]
 *   php run-golden.php compare runs/a.json runs/b.json
 *
 * Authentication is taken from the environment, never from arguments (they end up in shell history):
 *   ASKREX_GOLDEN_COOKIE  backoffice session cookie, e.g. "PHPSESSID=..." (channel backoffice)
 *   ASKREX_GOLDEN_TOKEN   app access token (channel app, header x-access-token)
 *
 * A raw file for "score" is {"answers": [{"id": "bo-01", "text": "...", "seconds": 12.3, "error": null}, ...]}.
 */

declare(strict_types=1);

const QUESTIONS_FILE = __DIR__ . '/questions.json';
const TIMEOUT_SECONDS = 420;

/** @return array<string, string> --key=value options */
function options(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 2) as $arg) {
        if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
            $options[$m[1]] = $m[2];
        }
    }
    return $options;
}

/** @return array<int, array<string, mixed>> */
function questions(?string $channel, ?string $only): array
{
    $all = json_decode((string) file_get_contents(QUESTIONS_FILE), true)['questions'];
    $ids = $only ? array_map('trim', explode(',', $only)) : null;
    return array_values(array_filter($all, function (array $q) use ($channel, $ids) {
        return ($channel === null || $q['channel'] === $channel) && ($ids === null || in_array($q['id'], $ids, true));
    }));
}

/**
 * Scores one answer: every expect group needs one of its texts; no must_not text may occur.
 *
 * @return array{pass: bool, missing: array<int, array<int, string>>, forbidden: array<int, string>}
 */
function score(array $question, string $text): array
{
    $haystack = mb_strtolower($text);
    $missing = [];
    foreach ($question['expect'] ?? [] as $group) {
        $found = false;
        foreach ($group as $needle) {
            if (mb_strpos($haystack, mb_strtolower((string) $needle)) !== false) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $missing[] = $group;
        }
    }
    $forbidden = array_values(array_filter($question['must_not'] ?? [], function ($needle) use ($haystack) {
        return mb_strpos($haystack, mb_strtolower((string) $needle)) !== false;
    }));
    return ['pass' => $text !== '' && empty($missing) && empty($forbidden), 'missing' => $missing, 'forbidden' => $forbidden];
}

/** The answer's text plus its tables, flattened, so facts shown in a table count too. */
function answerText(array $message): string
{
    $parts = [(string) ($message['text'] ?? '')];
    foreach ($message['tables'] ?? [] as $table) {
        $parts[] = (string) ($table['title'] ?? '');
        $parts[] = implode(' ', array_map('strval', $table['columns'] ?? []));
        foreach ($table['rows'] ?? [] as $row) {
            $parts[] = implode(' ', array_map(function ($cell) {
                return is_scalar($cell) ? (string) $cell : json_encode($cell);
            }, (array) $row));
        }
    }
    return trim(implode("\n", $parts));
}

/** @return array{status: int, body: string, seconds: float} */
function post(string $url, array $payload, array $headers): array
{
    $start = microtime(true);
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => TIMEOUT_SECONDS,
    ]);
    $body = (string) curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    return ['status' => $status, 'body' => $body, 'seconds' => round(microtime(true) - $start, 1)];
}

/** Asks one question on a new conversation. */
function ask(string $base, array $question): array
{
    if ($question['channel'] === 'app') {
        $token = (string) getenv('ASKREX_GOLDEN_TOKEN');
        $response = post(rtrim($base, '/') . '/apiv2/assistant/chat', ['message' => $question['question'], 'mode' => $question['mode'],
            'request_id' => bin2hex(random_bytes(8))], ['x-access-token: ' . $token]);
    } else {
        $cookie = (string) getenv('ASKREX_GOLDEN_COOKIE');
        $response = post(rtrim($base, '/') . '/assistant/chat', ['message' => $question['question'], 'mode' => $question['mode'],
            'conversation_id' => null, 'request_id' => bin2hex(random_bytes(8))], ['Cookie: ' . $cookie]);
    }
    $data = json_decode($response['body'], true) ?: [];
    $message = $data['message'] ?? null;
    return [
        'id' => $question['id'],
        'text' => is_array($message) ? answerText($message) : '',
        'seconds' => $response['seconds'],
        'error' => is_array($message) ? null : ($data['error'] ?? 'HTTP ' . $response['status']),
        'conversation_id' => $data['conversation_id'] ?? null,
    ];
}

/** Scores raw answers against the questions and writes the run file. */
function scoreRun(array $answers, string $label, ?string $out): array
{
    $byId = [];
    foreach (json_decode((string) file_get_contents(QUESTIONS_FILE), true)['questions'] as $q) {
        $byId[$q['id']] = $q;
    }
    $results = [];
    foreach ($answers as $answer) {
        $question = $byId[$answer['id']] ?? null;
        if ($question === null) {
            continue;
        }
        $results[] = $answer + score($question, (string) ($answer['text'] ?? '')) + ['area' => $question['area'], 'mode' => $question['mode']];
    }
    $passed = count(array_filter($results, function ($r) {
        return $r['pass'];
    }));
    $run = ['label' => $label, 'run_at' => date('c'), 'passed' => $passed, 'total' => count($results), 'results' => $results];
    $out = $out ?: __DIR__ . '/runs/' . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9]+/i', '-', $label) . '.json';
    file_put_contents($out, json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    fwrite(STDOUT, "$passed / " . count($results) . " passed. Written: $out\n");
    foreach ($results as $r) {
        fwrite(STDOUT, sprintf("  %-6s %-5s %6.1fs %s\n", $r['id'], $r['pass'] ? 'PASS' : 'FAIL', (float) $r['seconds'], $r['error'] ?? ''));
    }
    return $run;
}

$command = $argv[1] ?? '';
$opts = options($argv);
if ($command === 'ask') {
    $answers = [];
    foreach (questions($opts['channel'] ?? null, $opts['only'] ?? null) as $question) {
        fwrite(STDOUT, "Asking {$question['id']}...\n");
        $answers[] = ask($opts['base'] ?? 'http://localhost', $question);
    }
    scoreRun($answers, ($opts['channel'] ?? 'all') . '-' . parse_url($opts['base'] ?? 'http://localhost', PHP_URL_HOST), $opts['out'] ?? null);
} elseif ($command === 'score') {
    $raw = json_decode((string) file_get_contents((string) ($opts['in'] ?? '')), true) ?: [];
    scoreRun($raw['answers'] ?? [], (string) ($raw['label'] ?? 'scored'), $opts['out'] ?? null);
} elseif ($command === 'compare') {
    $a = json_decode((string) file_get_contents($argv[2] ?? ''), true);
    $b = json_decode((string) file_get_contents($argv[3] ?? ''), true);
    $bResults = array_column($b['results'], null, 'id');
    fwrite(STDOUT, "{$a['label']}: {$a['passed']}/{$a['total']}   {$b['label']}: {$b['passed']}/{$b['total']}\n");
    foreach ($a['results'] as $r) {
        $other = $bResults[$r['id']] ?? null;
        fwrite(STDOUT, sprintf("  %-6s %-5s -> %-5s\n", $r['id'], $r['pass'] ? 'PASS' : 'FAIL', $other ? ($other['pass'] ? 'PASS' : 'FAIL') : '-'));
    }
} else {
    fwrite(STDERR, "Usage: php run-golden.php ask|score|compare ... (see the file header)\n");
    exit(1);
}
