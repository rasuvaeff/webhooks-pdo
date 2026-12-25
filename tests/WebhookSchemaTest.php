<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests;

use Rasuvaeff\WebhooksPdo\WebhookSchema;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(WebhookSchema::class)]
final class WebhookSchemaTest
{
    public function givesTheStatementsOfADriver(): void
    {
        $statements = WebhookSchema::forDriver('mysql', 'd', 'n');

        Assert::count($statements, 6);
        Assert::string($statements[0])->contains('CREATE TABLE `d`');
        Assert::string($statements[4])->contains('CREATE TABLE `n`');
        Assert::string(WebhookSchema::forDriver('pgsql')[0])->contains('CREATE TABLE "webhook_deliveries"');
        Assert::string(WebhookSchema::forDriver('pgsql')[4])->contains('CREATE TABLE "webhook_nonces"');
    }

    public function givesTheStatementsOfAConnection(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        Assert::same(WebhookSchema::forConnection($pdo), WebhookSchema::forDriver('sqlite'));
        Assert::same(WebhookSchema::forConnection($pdo, 'd', 'n'), WebhookSchema::forDriver('sqlite', 'd', 'n'));
    }

    public function createsBothTablesAndTheirIndexes(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        WebhookSchema::create($pdo);
        WebhookSchema::create($pdo, 'd', 'n');

        $names = $pdo->query("SELECT name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);

        Assert::same($names, [
            'd',
            'idx_d_claimed_by',
            'idx_d_event_id',
            'idx_d_status_created',
            'idx_n_created_at',
            'idx_webhook_deliveries_claimed_by',
            'idx_webhook_deliveries_event_id',
            'idx_webhook_deliveries_status_created',
            'idx_webhook_nonces_created_at',
            'n',
            'webhook_deliveries',
            'webhook_nonces',
        ]);
    }

    public function rejectsAnInvalidDeliveryTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "my deliveries"');

        WebhookSchema::forDriver('sqlite', 'my deliveries');
    }

    public function rejectsAnInvalidNonceTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "my nonces"');

        WebhookSchema::forConnection(new \PDO('sqlite::memory:'), 'd', 'my nonces');
    }

    public function rejectsAnUnsupportedDriver(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "sqlsrv"');

        WebhookSchema::forDriver('sqlsrv');
    }
}
