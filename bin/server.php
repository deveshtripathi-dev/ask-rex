<?php

/**
 * Registers or updates a REX server in the brain's server registry.
 *
 * Usage:
 *   php bin/server.php save <id> <name> <environment> <backoffice_door_url> [app_door_url] [status]
 *
 * The server secret is read from the environment variable ASKREX_SERVER_SECRET (never from arguments, which end up in
 * shell history). Put the same secret in that REX server's config (ai.service.secret).
 */

require __DIR__ . '/../vendor/autoload.php';

use AskRex\Registry\ServerRegistry;
use AskRex\Support\Config;
use AskRex\Support\Database;

$config = Config::load(__DIR__ . '/../config.php');
Database::connect($config);
$registry = new ServerRegistry((string) $config->get('master_key'));

if (($argv[1] ?? '') !== 'save' || count($argv) < 6) {
    fwrite(STDERR, "Usage: php bin/server.php save <id> <name> <environment> <backoffice_door_url> [app_door_url] [status]\n");
    exit(1);
}
$secret = (string) getenv('ASKREX_SERVER_SECRET');
$registry->save([
    'id' => $argv[2],
    'name' => $argv[3],
    'environment' => $argv[4],
    'backoffice_door_url' => $argv[5],
    'app_door_url' => $argv[6] ?? null,
    'status' => $argv[7] ?? 'paused',
], $secret);
echo "Server {$argv[2]} saved.\n";
