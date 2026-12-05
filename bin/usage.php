<?php

/**
 * AI usage and cost per server, provider and model for one month (from ai_messages).
 *
 * Usage:
 *   php bin/usage.php [YYYY-MM] [server_id]     default: this month, all servers
 *
 * Cost is the list price of the cloud providers (Pricing); our own models ("own", "ollama") show tokens only, their
 * cost is the GPU server.
 */

require __DIR__ . '/../vendor/autoload.php';

use AskRex\Support\Config;
use AskRex\Support\Database;
use Illuminate\Database\Capsule\Manager as DB;

$month = $argv[1] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    fwrite(STDERR, "Usage: php bin/usage.php [YYYY-MM] [server_id]\n");
    exit(1);
}
Database::connect(Config::load(__DIR__ . '/../config.php'));

$from = $month . '-01 00:00:00';
$until = date('Y-m-d H:i:s', (int) strtotime($from . ' +1 month'));
$query = DB::table('ai_messages')
    ->where('role', 'assistant')
    ->where('created_at', '>=', $from)
    ->where('created_at', '<', $until)
    ->groupBy('server_id', 'provider', 'model')
    ->orderBy('server_id')->orderBy('provider')->orderBy('model')
    ->selectRaw('server_id, provider, model, COUNT(*) AS calls, COUNT(DISTINCT conversation_id) AS conversations,'
        . ' SUM(input_tokens) AS input, SUM(output_tokens) AS output, SUM(cache_read_tokens) AS cache_read,'
        . ' SUM(cost_usd) AS cost');
if (isset($argv[2])) {
    $query->where('server_id', $argv[2]);
}
$rows = $query->get();

$line = "%-12s %-8s %-28s %7s %7s %12s %10s %12s %10s\n";
printf($line, 'server', 'provider', 'model', 'calls', 'convs', 'input', 'output', 'cache read', 'cost $');
$totals = [];
foreach ($rows as $row) {
    vprintf($line, [
        $row->server_id,
        $row->provider,
        mb_strimwidth((string) $row->model, 0, 28),
        $row->calls,
        $row->conversations,
        number_format((float) $row->input),
        number_format((float) $row->output),
        number_format((float) $row->cache_read),
        $row->cost === null ? '-' : number_format((float) $row->cost, 2),
    ]);
    $key = $row->server_id . ' ' . $row->provider;
    $totals[$key] = ($totals[$key] ?? 0.0) + (float) $row->cost;
}
if (empty($totals)) {
    echo "No AI usage in $month.\n";
    exit(0);
}
echo "\nCost per server and provider in $month:\n";
foreach ($totals as $key => $cost) {
    printf("  %-24s %10s\n", $key, number_format($cost, 2));
}
printf("  %-24s %10s\n", 'total', number_format(array_sum($totals), 2));
