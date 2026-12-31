<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Internal;

use Rasuvaeff\WebhooksPdo\Internal\Dialects;
use Rasuvaeff\WebhooksPdo\Internal\MysqlDialect;
use Rasuvaeff\WebhooksPdo\Internal\PgsqlDialect;
use Rasuvaeff\WebhooksPdo\Internal\SqliteDialect;
use Rasuvaeff\WebhooksPdo\Internal\TableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

/**
 * The SQL each dialect emits, as text, and how it reads a failure. Whether a
 * server agrees is the Integration suite's question.
 */
#[Test]
#[Covers(Dialects::class)]
#[Covers(SqliteDialect::class)]
#[Covers(MysqlDialect::class)]
#[Covers(PgsqlDialect::class)]
final class DialectsTest
{
    public function picksTheDialectByDriverName(): void
    {
        Assert::instanceOf(Dialects::forDriver('sqlite'), SqliteDialect::class);
        Assert::instanceOf(Dialects::forDriver('mysql'), MysqlDialect::class);
        Assert::instanceOf(Dialects::forDriver('pgsql'), PgsqlDialect::class);
        Assert::instanceOf(Dialects::forConnection(new \PDO('sqlite::memory:')), SqliteDialect::class);
    }

    public function rejectsADriverItHasNoSqlFor(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "oci"');

        Dialects::forDriver('oci');
    }

    public function rejectsWhatIsNotADriverName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "int"');

        Dialects::forDriver(42);
    }

    public function sqliteSpeaksSqlite(): void
    {
        $dialect = new SqliteDialect();

        Assert::same($dialect->quote('order'), '"order"');
        Assert::same($dialect->quoteTable(new TableName('t')), '"t"');
        Assert::same($dialect->quoteTable(new TableName('aux.t')), '"aux"."t"');
        Assert::same($dialect->upsertClause(['a', 'b']), 'ON CONFLICT ("id") DO UPDATE SET "a" = excluded."a", "b" = excluded."b"');
        Assert::same($dialect->unlessPresentClause(), 'ON CONFLICT ("nonce") DO NOTHING');
        Assert::false($dialect->isDuplicateKey(self::failure('23000', 19)));
        Assert::same($dialect->writeLockBegin(), 'BEGIN IMMEDIATE');
        Assert::true($dialect->holdsNul());
        Assert::same($dialect->storableText("a\0\xFF"), "a\0\xFF");
    }

    public function mysqlSpeaksMysql(): void
    {
        $dialect = new MysqlDialect();

        Assert::same($dialect->quote('order'), '`order`');
        Assert::same($dialect->quoteTable(new TableName('t')), '`t`');
        Assert::same($dialect->quoteTable(new TableName('app.t')), '`app`.`t`');
        Assert::same($dialect->upsertClause(['a', 'b']), 'ON DUPLICATE KEY UPDATE `a` = VALUES(`a`), `b` = VALUES(`b`)');
        Assert::same($dialect->unlessPresentClause(), '');
        Assert::true($dialect->isDuplicateKey(self::failure('23000', 1062)));
        Assert::false($dialect->isDuplicateKey(self::failure('23000', 1048)));
        Assert::false($dialect->isDuplicateKey(new \PDOException('no details')));
        Assert::null($dialect->writeLockBegin());
        Assert::true($dialect->holdsNul());
        Assert::same($dialect->storableText("a\0\xFF"), "a\0\u{FFFD}");
        Assert::same($dialect->storableText(str_repeat('x', 65_535)), str_repeat('x', 65_535));
        Assert::same($dialect->storableText(str_repeat('x', 65_534) . 'я'), str_repeat('x', 65_534));
    }

    public function pgsqlSpeaksPostgresql(): void
    {
        $dialect = new PgsqlDialect();

        Assert::same($dialect->quote('order'), '"order"');
        Assert::same($dialect->quoteTable(new TableName('t')), '"t"');
        Assert::same($dialect->quoteTable(new TableName('app.t')), '"app"."t"');
        Assert::same($dialect->upsertClause(['a', 'b']), 'ON CONFLICT ("id") DO UPDATE SET "a" = excluded."a", "b" = excluded."b"');
        Assert::same($dialect->unlessPresentClause(), 'ON CONFLICT ("nonce") DO NOTHING');
        Assert::false($dialect->isDuplicateKey(self::failure('23505', 7)));
        Assert::null($dialect->writeLockBegin());
        Assert::false($dialect->holdsNul());
        Assert::same($dialect->storableText("a\0\xFF"), "a\u{FFFD}\u{FFFD}");
        Assert::same(\strlen($dialect->storableText(str_repeat('x', 70_000))), 70_000);
    }

    public function sqliteSchemaNamesTheDatabaseOnTheIndex(): void
    {
        $dialect = new SqliteDialect();

        Assert::same(\array_slice($dialect->deliverySchema(new TableName('d')), 1), [
            'CREATE INDEX "idx_d_status_created" ON "d" ("status", "created_at")',
            'CREATE INDEX "idx_d_event_id" ON "d" ("event_id")',
            'CREATE INDEX "idx_d_claimed_by" ON "d" ("claimed_by")',
        ]);
        Assert::same(\array_slice($dialect->deliverySchema(new TableName('aux.d')), 1), [
            'CREATE INDEX "aux"."idx_aux_d_status_created" ON "d" ("status", "created_at")',
            'CREATE INDEX "aux"."idx_aux_d_event_id" ON "d" ("event_id")',
            'CREATE INDEX "aux"."idx_aux_d_claimed_by" ON "d" ("claimed_by")',
        ]);
        Assert::same($this->squash($dialect->deliverySchema(new TableName('aux.d'))[0]), 'CREATE TABLE "aux"."d" ('
            . ' "id" varchar(32) NOT NULL PRIMARY KEY, "event_id" varchar(255) NOT NULL, "event_type" varchar(255) NOT NULL,'
            . ' "endpoint_url" text NOT NULL, "status" varchar(32) NOT NULL, "created_at" varchar(30) NOT NULL,'
            . ' "attempts" integer NOT NULL DEFAULT 0, "last_attempt_at" varchar(30), "last_error" text,'
            . ' "claimed_at" varchar(30), "claimed_by" varchar(32) )');
        Assert::same(array_map($this->squash(...), $dialect->nonceSchema(new TableName('aux.n'))), [
            'CREATE TABLE "aux"."n" ( "nonce" varchar(255) NOT NULL PRIMARY KEY, "created_at" varchar(30) NOT NULL )',
            'CREATE INDEX "aux"."idx_aux_n_created_at" ON "n" ("created_at")',
        ]);
        Assert::same($dialect->nonceSchema(new TableName('n'))[1], 'CREATE INDEX "idx_n_created_at" ON "n" ("created_at")');
    }

    public function mysqlSchemaComparesKeysByteForByte(): void
    {
        $dialect = new MysqlDialect();

        Assert::same(\array_slice($dialect->deliverySchema(new TableName('app.d')), 1), [
            'CREATE INDEX `idx_app_d_status_created` ON `app`.`d` (`status`, `created_at`)',
            'CREATE INDEX `idx_app_d_event_id` ON `app`.`d` (`event_id`)',
            'CREATE INDEX `idx_app_d_claimed_by` ON `app`.`d` (`claimed_by`)',
        ]);
        Assert::same($this->squash($dialect->deliverySchema(new TableName('d'))[0]), 'CREATE TABLE `d` ('
            . ' `id` varbinary(32) NOT NULL PRIMARY KEY, `event_id` varchar(255) NOT NULL, `event_type` varchar(255) NOT NULL,'
            . ' `endpoint_url` text NOT NULL, `status` varchar(32) NOT NULL, `created_at` varchar(30) NOT NULL,'
            . ' `attempts` integer NOT NULL DEFAULT 0, `last_attempt_at` varchar(30), `last_error` text,'
            . ' `claimed_at` varchar(30), `claimed_by` varchar(32) )');
        Assert::same(array_map($this->squash(...), $dialect->nonceSchema(new TableName('app.n'))), [
            'CREATE TABLE `app`.`n` ( `nonce` varbinary(255) NOT NULL PRIMARY KEY, `created_at` varchar(30) NOT NULL )',
            'CREATE INDEX `idx_app_n_created_at` ON `app`.`n` (`created_at`)',
        ]);
    }

    public function pgsqlSchemaKeepsTheIndexNameUnqualified(): void
    {
        $dialect = new PgsqlDialect();

        Assert::same(\array_slice($dialect->deliverySchema(new TableName('app.d')), 1), [
            'CREATE INDEX "idx_app_d_status_created" ON "app"."d" ("status", "created_at")',
            'CREATE INDEX "idx_app_d_event_id" ON "app"."d" ("event_id")',
            'CREATE INDEX "idx_app_d_claimed_by" ON "app"."d" ("claimed_by")',
        ]);
        Assert::same($this->squash($dialect->deliverySchema(new TableName('d'))[0]), 'CREATE TABLE "d" ('
            . ' "id" varchar(32) NOT NULL PRIMARY KEY, "event_id" varchar(255) NOT NULL, "event_type" varchar(255) NOT NULL,'
            . ' "endpoint_url" text NOT NULL, "status" varchar(32) NOT NULL, "created_at" varchar(30) NOT NULL,'
            . ' "attempts" integer NOT NULL DEFAULT 0, "last_attempt_at" varchar(30), "last_error" text,'
            . ' "claimed_at" varchar(30), "claimed_by" varchar(32) )');
        Assert::same(array_map($this->squash(...), $dialect->nonceSchema(new TableName('app.n'))), [
            'CREATE TABLE "app"."n" ( "nonce" varchar(255) NOT NULL PRIMARY KEY, "created_at" varchar(30) NOT NULL )',
            'CREATE INDEX "idx_app_n_created_at" ON "app"."n" ("created_at")',
        ]);
    }

    private static function failure(string $sqlState, int $code): \PDOException
    {
        $failure = new \PDOException('failure');
        $failure->errorInfo = [$sqlState, $code, 'failure'];

        return $failure;
    }

    private function squash(string $sql): string
    {
        return (string) preg_replace('/\s+/', ' ', $sql);
    }
}
