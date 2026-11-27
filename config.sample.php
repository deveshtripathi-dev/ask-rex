<?php

/**
 * Ask REX service configuration. Copy to config.php and fill in; config.php is never committed.
 * Secrets (keys, passwords) only ever go in config.php or the environment, never in this file.
 */

return [
    // Central database of the brain (MySQL 9.x; a 9.x LTS release in production).
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'ask_rex',
        'user' => '',
        'password' => '',
    ],

    // Model providers. A provider without a key is not used. The router (phase 3) picks one per request.
    'providers' => [
        'gemini' => ['api_key' => '', 'model' => 'gemini-3.8-flash', 'fallback_models' => ['gemini-3.6-flash', 'gemini-2.5-flash']],
        'claude' => ['api_key' => '', 'model' => 'claude-sonnet-5-5'],
        // Our own open-weight model behind an OpenAI-compatible API (vLLM), phase 3.
        'own' => ['base_url' => '', 'api_key' => '', 'model' => ''],
    ],

    // Embedding model for the knowledge base (phase 2).
    'embeddings' => ['provider' => 'gemini', 'model' => 'gemini-embedding-001', 'dimensions' => 768],

    // Limits, as in REX today.
    'limits' => [
        'max_tool_turns' => 12,
        'max_seconds' => 150,
        'max_questions_per_hour' => 30,
        'max_tokens_per_day' => 2000000,
    ],

    // REX servers are registered in the database table `servers` (see docs/contracts/server-registry.md), not here.
];
