<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Support;

use Rasuvaeff\WebhooksPdo\WebhookSchema;

/**
 * The database the Integration suite runs on: `WEBHOOKS_TEST_DB` names a live
 * `mysql`, `mariadb` or `pgsql` server; without it the suite runs on a SQLite
 * file, which two connections and several processes can share.
 */
final class TestDatabase
{
    public static function name(): string
    {
        $database = getenv('WEBHOOKS_TEST_DB');

        return \in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true) ? $database : 'sqlite';
    }

    /**
     * @return array{string, ?string, ?string} DSN, user, password
     */
    public static function credentials(): array
    {
        return match (self::name()) {
            'mysql' => [sprintf('mysql:host=127.0.0.1;port=%s;dbname=webhooks', getenv('WEBHOOKS_TEST_MYSQL_PORT') ?: '3306'), 'root', 'webhooks'],
            'mariadb' => [sprintf('mysql:host=127.0.0.1;port=%s;dbname=webhooks', getenv('WEBHOOKS_TEST_MARIADB_PORT') ?: '3307'), 'root', 'webhooks'],
            'pgsql' => [sprintf('pgsql:host=127.0.0.1;port=%s;dbname=webhooks', getenv('WEBHOOKS_TEST_PGSQL_PORT') ?: '5432'), 'postgres', 'webhooks'],
            default => ['sqlite:' . sys_get_temp_dir() . '/webhooks-pdo-' . getmypid() . '.sqlite', null, null],
        };
    }

    public static function connect(): \PDO
    {
        return self::open(...self::credentials());
    }

    public static function open(string $dsn, ?string $user, ?string $password): \PDO
    {
        // seconds a SQLite writer waits for another one; ignored elsewhere
        return new \PDO($dsn, $user, $password, [\PDO::ATTR_TIMEOUT => 30]);
    }

    /**
     * A connection to empty tables of deliveries and nonces.
     */
    public static function fresh(string $deliveryTable = 'webhook_deliveries', string $nonceTable = 'webhook_nonces'): \PDO
    {
        $pdo = self::connect();
        $pdo->exec('DROP TABLE IF EXISTS ' . $deliveryTable);
        $pdo->exec('DROP TABLE IF EXISTS ' . $nonceTable);
        WebhookSchema::create($pdo, $deliveryTable, $nonceTable);

        return $pdo;
    }
}
