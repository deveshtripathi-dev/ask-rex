<?php

/**
 * Security checks of a REX door (docs/contracts/door-protocol.md), run against a development or test server, never
 * production: it needs that server's REX config (the token key, which only REX holds) and calls its door as the brain
 * does, with good and bad signatures and tokens.
 *
 *   php tests/security/door-security.php --rex-config=D:/xampp/htdocs/rex/config.inc.php --door=http://localhost/mcp
 *       --user=2 [--planner=<user id> --foreign-project=<project id the planner may not see>] [--readonly=<user id>]
 *
 * --user: an active user with Ask REX (and, for the Diagnose checks, backoffice-ai-diagnose or dev).
 * Exit code 1 when a check fails.
 */

use AskRex\Mcp\DoorToolSet;
use AskRex\Mcp\DoorClient;
use AskRex\Mcp\DoorException;
use TrumanScout\Assistant\Door\RequestSignature;
use TrumanScout\Assistant\Door\UserToken;

require __DIR__ . '/../../vendor/autoload.php';

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $match)) {
        $options[$match[1]] = $match[2];
    }
}
foreach (['rex-config', 'door', 'user'] as $required) {
    if (!isset($options[$required])) {
        fwrite(STDERR, "Give --rex-config, --door and --user (see the header of this file).\n");
        exit(2);
    }
}
$rex = include $options['rex-config'];
$shared = dirname($options['rex-config']) . '/shared-library/src/TrumanScout/Assistant/Door/';
foreach (['DoorAuthException', 'RequestSignature', 'UserToken'] as $class) {
    require_once $shared . $class . '.php';
}
if (!empty($rex['environment']['production']) || !in_array($rex['db']['host'] ?? '', ['localhost', '127.0.0.1'], true) && empty($options['remote-test'])) {
    fwrite(STDERR, "This REX config is not a local development server; add --remote-test=1 only for a test server.\n");
    exit(2);
}
$service = $rex['ai']['service'];
$serverId = (string) $service['server_id'];
$userId = (int) $options['user'];
$failed = 0;

$token = function (int $user, array $claims = [], string $ctx = 'backoffice', ?string $key = null, ?string $server = null, int $lifetime = 300) use ($service, $serverId) {
    return UserToken::issue($key ?? (string) $service['token_key'], $server ?? $serverId, $user, $ctx, 'user', $claims, $lifetime);
};
/** A raw door call: returns the JSON-RPC error code, or 0 for a result. */
$raw = function (string $method, array $params, string $userToken, ?string $secret = null) use ($options, $service, $serverId): array {
    $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $userToken];
    foreach (RequestSignature::headers($secret ?? (string) $service['secret'], $serverId, $body) as $name => $value) {
        $headers[] = "$name: $value";
    }
    $curl = curl_init($options['door']);
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $response = json_decode((string) curl_exec($curl), true);
    curl_close($curl);
    return is_array($response) ? $response : ['error' => ['code' => 'no JSON']];
};
$check = function (string $label, bool $ok, string $detail = '') use (&$failed) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : " ($detail)") . "\n";
    $failed += $ok ? 0 : 1;
};
$code = function (array $response) {
    return $response['error']['code'] ?? 0;
};
$door = function (string $userToken) use ($options, $service, $serverId) {
    return new DoorClient($options['door'], $serverId, (string) $service['secret'], $userToken, 'security-test', 0);
};

// Authentication: signature and user token.
$good = $token($userId);
$check('good token and signature are accepted', $code($raw('tools/list', [], $good)) === 0);
$check('wrong server secret is refused', $code($raw('tools/list', [], $good, bin2hex(random_bytes(32)))) === -32001);
$check('token signed with another key is refused', $code($raw('tools/list', [], $token($userId, [], 'backoffice', bin2hex(random_bytes(32))))) === -32001);
$check('token of another server is refused', $code($raw('tools/list', [], $token($userId, [], 'backoffice', null, 'other-server'))) === -32001);
$check('app token on the backoffice door is refused', $code($raw('tools/list', [], $token($userId, [], 'app'))) === -32001);
$check('expired token is refused', $code($raw('tools/list', [], $token($userId, [], 'backoffice', null, null, -120))) === -32001);
$check('unknown user is refused', $code($raw('tools/list', [], $token(999999999))) === -32001);
$check('garbage token is refused', $code($raw('tools/list', [], 'abc.def.ghi')) === -32001);

// Write tools only propose, and need the conversation.
$noConversation = $raw('tools/call', ['name' => 'propose_action', 'arguments' => ['name' => 'run_export', 'input' => []]], $good);
$check('write tool without conversation id is refused', in_array($code($noConversation), [-32602, -32002], true));

// Scope: a planner does not see another client's project.
if (isset($options['planner'], $options['foreign-project'])) {
    $result = $door($token((int) $options['planner']))->callTool('run_sql', ['sql' => 'SELECT id FROM v_projects WHERE id = '
        . (int) $options['foreign-project']]);
    $check(
        'planner does not see a project outside the scope',
        strpos((string) ($result['content'][0]['text'] ?? ''), '"row_count":"0"') !== false,
        mb_substr((string) ($result['content'][0]['text'] ?? ''), 0, 200)
    );
}

// Read-only users: no write tools offered.
if (isset($options['readonly'])) {
    $tools = array_column($door($token((int) $options['readonly']))->listTools(), 'annotations');
    $check('read-only user gets no write tools', !in_array('write', array_column($tools, 'kind'), true));
}

// Production servers: test-data tools hidden by the brain even when a door offers them.
$fake = new class ('http://127.0.0.1:9/mcp', $serverId, 'x', 'x', 'x', 0) extends DoorClient {
    public function listTools(): array
    {
        return [['name' => 'propose_test_data'], ['name' => 'propose_cleanup'], ['name' => 'run_sql']];
    }
};
$check('production hides test-data tools', array_column((new DoorToolSet($fake, true))->definitions(), 'name') === ['run_sql']);
$check('production refuses test-data tool calls', (new DoorToolSet($fake, true))->execute('propose_test_data', [])['is_error'] === true);
$check('development keeps test-data tools', count((new DoorToolSet($fake, false))->definitions()) === 3);

// Diagnose: needs a ticket, read only, personal data masked.
$check('Diagnose without ticket is refused', $code($raw('tools/list', [], $token($userId, ['mode' => 'diagnose']))) === -32001);
$check('Diagnose with a bad ticket is refused', $code($raw('tools/list', [], $token($userId, ['mode' => 'diagnose', 'tkt' => "x'; DROP"]))) === -32001);
$diagnose = $token($userId, ['mode' => 'diagnose', 'tkt' => 'RD-391']);
$diagnoseTools = $raw('tools/list', [], $diagnose);
$kinds = array_unique(array_column(array_column($diagnoseTools['result']['tools'] ?? [], 'annotations'), 'kind'));
$check('Diagnose offers only read tools', !empty($diagnoseTools['result']['tools']) && $kinds === ['read'], json_encode($diagnoseTools['error'] ?? $kinds));
$write = $raw('tools/call', ['name' => 'propose_action', 'arguments' => [], '_meta' => ['askrex/conversationId' => 1]], $diagnose);
$check('Diagnose refuses write tools', $code($write) === -32002);
try {
    $text = (string) ($door($diagnose)->callTool('run_sql', ['sql' => 'SELECT id, email FROM v_users WHERE email LIKE \'%@%\' LIMIT 3'])['content'][0]['text'] ?? '');
    $check('Diagnose masks emails', strpos($text, '@') === false && strpos($text, '[email]') !== false, mb_substr($text, 0, 200));
} catch (DoorException $e) {
    $check('Diagnose masks emails', false, $e->getMessage());
}

echo $failed === 0 ? "All checks passed.\n" : "$failed check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
