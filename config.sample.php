<?php

/**
 * Ask REX service configuration. Copy to config.php and fill in; config.php is never committed.
 * Secrets (keys, passwords) only ever go in config.php or the environment, never in this file.
 * The ai.* keys are the same as in REX's config.inc.php, so the engine moved from REX reads them unchanged.
 */

return [
    // Central database of the brain (MySQL 9.x in production for vector search; MySQL 8 works for phase 1).
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'ask_rex',
        'user' => '',
        'password' => '',
    ],

    // Encrypts the server secrets in the servers table (sodium secretbox): 64 hex characters (32 random bytes).
    'master_key' => '',

    // Log folder (default storage/logs).
    'log_dir' => '',

    'environment' => [
        'debug' => false, // true allows the demo model when no provider key is set
    ],

    'ai' => [
        'provider' => 'gemini', // gemini or claude; phase 3 adds the router and our own model
        'gemini_api_key' => '',
        'gemini_model' => 'gemini-3.8-flash',
        'gemini_fallback_models' => ['gemini-3.6-flash', 'gemini-2.5-flash'],
        'anthropic_api_key' => '',
        'model' => 'claude-sonnet-5-5',
        'effort' => 'medium',
        'prices' => [],
        'max_tool_turns' => 8,
        'max_messages_per_hour' => 30,
        'max_tokens_per_day' => 2000000,
        'attachments' => ['max_mb' => 10, 'keep_days' => 90],
    ],
];
