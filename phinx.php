<?php

// Phinx configuration for the central Ask REX database; the connection comes from config.php.
$config = require __DIR__ . '/config.php';

return [
    'paths' => ['migrations' => __DIR__ . '/migrations'],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'main',
        'main' => [
            'adapter' => 'mysql',
            'host' => $config['db']['host'],
            'port' => $config['db']['port'],
            'name' => $config['db']['name'],
            'user' => $config['db']['user'],
            'pass' => $config['db']['password'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ],
    ],
];
