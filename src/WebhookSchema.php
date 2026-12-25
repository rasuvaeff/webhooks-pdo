<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo;

use Rasuvaeff\WebhooksPdo\Internal\Dialects;
use Rasuvaeff\WebhooksPdo\Internal\TableName;

/**
 * The DDL of the tables of deliveries and nonces, ready to run or to paste
 * into a migration of whatever tool the application already uses. The
 * package runs no migrations of its own.
 *
 * The tables have the columns and indexes of the ones
 * `rasuvaeff/yii3-webhooks-db` creates, so both pairs of storages can work on
 * the same rows.
 *
 * @api
 */
final readonly class WebhookSchema
{
    /**
     * The statements for the database behind the connection: the table of
     * deliveries with its indexes, then the table of nonces with its index.
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function forConnection(\PDO $pdo, string $deliveryTable = 'webhook_deliveries', string $nonceTable = 'webhook_nonces'): array
    {
        $dialect = Dialects::forConnection($pdo);

        return [...$dialect->deliverySchema(new TableName($deliveryTable)), ...$dialect->nonceSchema(new TableName($nonceTable))];
    }

    /**
     * The statements for a PDO driver name: `sqlite`, `mysql` (MySQL and
     * MariaDB) or `pgsql`.
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function forDriver(string $driver, string $deliveryTable = 'webhook_deliveries', string $nonceTable = 'webhook_nonces'): array
    {
        $dialect = Dialects::forDriver($driver);

        return [...$dialect->deliverySchema(new TableName($deliveryTable)), ...$dialect->nonceSchema(new TableName($nonceTable))];
    }

    /**
     * Creates both tables and their indexes. Not idempotent: a second call
     * fails on the existing table.
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function create(\PDO $pdo, string $deliveryTable = 'webhook_deliveries', string $nonceTable = 'webhook_nonces'): void
    {
        foreach (self::forConnection($pdo, $deliveryTable, $nonceTable) as $statement) {
            $pdo->exec($statement);
        }
    }
}
