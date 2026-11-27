<?php

namespace AskRex\Support;

use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Connects Illuminate Database (the query builder the engine uses) to the brain's own database. The brain has no
 * connection to any REX database.
 */
class Database
{
    public static function connect(Config $config): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => (string) ($config->get('db.host') ?: '127.0.0.1'),
            'port' => (int) ($config->get('db.port') ?: 3306),
            'database' => (string) $config->get('db.name'),
            'username' => (string) $config->get('db.user'),
            'password' => (string) $config->get('db.password'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
    }
}
