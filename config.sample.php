<?php

/**
 * Ask REX service configuration. Copy to config.php and fill in; config.php is never committed.
 * Secrets (keys, passwords) only ever go in config.php or the environment, never in this file.
 * The ai.* keys are the same as in REX's config.inc.php, so the engine moved from REX reads them unchanged.
 */

return [
    // Central database of the brain (MySQL 8; vector similarity is computed in the brain).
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
        'provider' => 'gemini', // gemini, claude, ollama or own: the model when no router rule applies
        'gemini_api_key' => '',
        'gemini_model' => 'gemini-3.8-flash',
        'gemini_fallback_models' => ['gemini-3.6-flash', 'gemini-2.5-flash'],
        'anthropic_api_key' => '',
        'model' => 'claude-sonnet-5-5',
        'effort' => 'medium',
        // Our own model on Ollama (provider ollama), e.g. Gemma 4. think: reason first (better, much slower on a CPU).
        'ollama_url' => 'http://127.0.0.1:11434',
        'ollama_model' => 'gemma4:e4b',
        'ollama_think' => false,
        'ollama_context' => 32768,
        'ollama_timeout' => 600,
        // Our own model on an OpenAI-compatible server (provider own), e.g. vLLM on the GPU server. Base URL with /v1.
        'own_url' => '',
        'own_model' => '',
        'own_api_key' => '', // vLLM --api-key, if set
        'own_timeout' => 600,
        // Model router: providers per task type (app, knowledge, assistant, setup, qc, tester, api, developer, diagnose, default), in order;
        // the next one answers when the first is not available. Only providers the server allows (servers.allowed_providers)
        // and that are configured here are used. Empty: ai.provider for everything.
        'router' => [
            // The rules of the architecture doc ("Router rules"); a task type moves to the own model only when it
            // scores close to the cloud model on the golden questions (and the QC accuracy report for qc).
            'rules' => [
                'app' => ['own', 'gemini', 'claude'],
                'knowledge' => ['own', 'gemini', 'claude'],
                'assistant' => ['gemini', 'claude', 'own'],
                'setup' => ['gemini', 'claude', 'own'],
                'qc' => ['gemini', 'claude'],
                'tester' => ['claude', 'gemini'],
                'api' => ['claude', 'gemini'],
                'developer' => ['claude', 'gemini'],
                'diagnose' => ['claude', 'gemini'],
                'default' => ['gemini', 'claude', 'own'],
            ],
        ],
        'prices' => [],
        'max_tool_turns' => 8,
        'time_budget' => 150, // seconds; after it no more tools, the model answers (raise for our own model on a CPU)
        'max_request_seconds' => 300, // PHP time limit of one request (above time_budget plus one model call)
        'max_messages_per_hour' => 30,
        'max_tokens_per_day' => 2000000,
        'attachments' => ['max_mb' => 10, 'keep_days' => 90],
    ],

    // Knowledge base (phase 2): finished Jira tickets shared by all REX servers, searched on words and meaning.
    // Nightly: bin/knowledge.php sync (new and changed finished tickets from Jira), then bin/knowledge.php index (embeds
    // them). bin/knowledge.php import copies a REX server's knowledge base once (module links and approved summaries).
    'knowledge' => [
        'enabled' => false, // true: search_knowledge and get_module_knowledge run on this knowledge base, not the REX server's copy
        'jira_base_url' => '', // e.g. https://<account>.atlassian.net, for the sync and the ticket links
        // Read-only Jira account of the sync; or the environment variables ASKREX_JIRA_EMAIL and ASKREX_JIRA_API_TOKEN.
        'jira' => ['email' => '', 'api_token' => ''],
        // Jira projects to copy. SR = support requests: how-to answers, with client details (email addresses are masked).
        'projects' => ['RD', 'FR', 'RBR', 'R3', 'TS', 'SR'],
        'statuses' => ['Closed', 'Done', 'Tested'], // statuses that count as finished
        'resolutions' => ['Done'], // tickets with other resolutions are stored but not searched
        // Read-only git checkouts for tagging tickets by the files their commits changed (bin/knowledge.php tag), e.g.
        // ['backoffice' => '/srv/git/rex3-backoffice-v2', 'shared-library' => ..., 'app_api' => ..., 'web_app' => ...].
        // Empty: tickets are tagged by their text and links only.
        'code_repos' => [],
        'code_branch' => 'development_features', // main branch whose code module summaries describe and are checked against
        'max_age_years' => 4,
        // Module summaries (bin/knowledge.php summaries), written with ai.provider and checked against the code
        // (code_repos) and the REX schema snapshot (bin/knowledge.php schema).
        'summaries' => [
            'per_night' => 3, // at most this many modules per nightly "summaries build --due"
            'auto_approve' => true, // a draft that passed the check is used at once; false: a person approves each one
        ],
        'keyword_weight' => 0.3, // weight of the keyword list against the meaning list (1) when merging results
        'min_similarity' => 0.45, // chunks less similar to the question are no meaning match
        'embeddings' => [
            'provider' => 'ollama',
            'url' => 'http://127.0.0.1:11434',
            'model' => 'embeddinggemma:300m', // empty: search on words only
            'dimensions' => 256,
        ],
    ],

    // Code tools (phase 5): search_code, read_code, find_implementation, find_code_changes, get_code_diff and
    // run_code_checks run here on a mirror of the REX repositories, for users whose door says code_review. Set up with
    // bin/code.php mirror (git clone --mirror, this machine's read-only git credentials); cron: bin/code.php fetch.
    'code' => [
        'mirror_dir' => '', // empty: storage/code
        // name => clone URL, or ['url' => ..., 'path' => ...]; a path may also be an existing read-only checkout.
        'repos' => [
            // 'backoffice' => 'git@bitbucket.org:<team>/rex3-backoffice-v2.git',
            // 'shared-library' => ..., 'app_api' => ..., 'web_app' => ...,
        ],
        'base_branch' => 'development_features',
        'merge_branches' => ['testing'], // find_code_changes also says whether a ticket branch is merged into these
        'fetch_on_request' => false, // true: fetch before a code question when the last fetch is older than stale_minutes
        'stale_minutes' => 60, // older mirrors: the tools say the code may be behind
        'checks' => [
            'php_binary' => '', // empty: detected (PHP command line)
            'autoload' => [], // repo => autoload files for PHPStan (sharper results), e.g. a checkout's vendor/autoload.php
        ],
    ],

    // Test browser (phase 5): browser_open, browser_act, browser_screenshot, browser_close for Tester mode with
    // "Test in browser", in one central runner (tools/browser-runner in this repository, started with RUNNER_SECRET,
    // RUNNER_ALLOWED_ORIGINS and RUNNER_PORT). The door logs the runner in as its browser-test user (test servers only).
    'browser' => [
        'enabled' => false,
        'runner_url' => 'http://127.0.0.1:8790',
        'runner_secret' => '', // the runner's RUNNER_SECRET, at least 16 characters
        // The test servers' backoffice addresses the browser may open (the runner checks its own list too).
        'allowed_origins' => [],
    ],
];
