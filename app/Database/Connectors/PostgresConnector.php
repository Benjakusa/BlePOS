<?php

namespace App\Database\Connectors;

use Illuminate\Database\Connectors\PostgresConnector as LaravelPostgresConnector;

class PostgresConnector extends LaravelPostgresConnector
{
    protected function getDsn(array $config)
    {
        return parent::getDsn($config).';connect_timeout='.(int) ($config['connect_timeout'] ?? 5);
    }
}
