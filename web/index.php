<?php

/**
 * Front controller of the Ask REX service. Only signed POST requests from registered REX servers are answered
 * (see AskRex\Chat\ChatApi). Point the web server's document root at this folder.
 */

require __DIR__ . '/../vendor/autoload.php';

use AskRex\Chat\ChatApi;
use AskRex\Registry\ServerRegistry;
use AskRex\Support\Config;
use AskRex\Support\Database;
use AskRex\Support\Log;

header('Content-Type: application/json');

try {
    $config = Config::load(__DIR__ . '/../config.php');
    // Our own model on a CPU can need many minutes per question (ai.max_request_seconds).
    set_time_limit((int) ($config->get('ai.max_request_seconds') ?: 300));
    if ($config->get('log_dir')) {
        Log::setDirectory((string) $config->get('log_dir'));
    }
    Database::connect($config);
    $headers = [];
    foreach ((function_exists('getallheaders') ? getallheaders() : []) ?: [] as $name => $value) {
        $headers[strtolower($name)] = (string) $value;
    }
    if (!isset($headers['authorization']) && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers['authorization'] = (string) $_SERVER['HTTP_AUTHORIZATION'];
    }
    $path = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
    $api = new ChatApi($config, new ServerRegistry((string) $config->get('master_key')));
    [$status, $response] = $api->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, (string) file_get_contents('php://input'), $headers);
} catch (\Throwable $e) {
    $ref = bin2hex(random_bytes(4));
    Log::write('ask-rex-errors.txt', '[' . gmdate('Y-m-d H:i:s') . "] $ref " . $e->getMessage() . "\n" . $e->getTraceAsString());
    [$status, $response] = [500, ['error' => 'Internal error.', 'ref' => $ref]];
}

http_response_code($status);
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
