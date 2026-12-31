<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests;

use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\Tests\Support\FixedClock;
use Rasuvaeff\WebhooksPdo\Tests\Support\SilentStatement;
use Rasuvaeff\WebhooksPdo\Tests\Support\SpyPdo;
use Rasuvaeff\WebhooksPdo\WebhookSchema;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PdoNonceStorage::class)]
final class PdoNonceStorageTest
{
    public function refusesAConnectionThatDoesNotThrow(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        Expect::exception(\InvalidArgumentException::class)->withMessage('The PDO connection must use PDO::ERRMODE_EXCEPTION');

        new PdoNonceStorage($pdo, new FixedClock());
    }

    public function refusesAConnectionThatOnlyWarns(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);

        Expect::exception(\InvalidArgumentException::class);

        new PdoNonceStorage($pdo, new FixedClock());
    }

    public function refusesAnInvalidTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "nonces; DROP TABLE users"');

        new PdoNonceStorage(new \PDO('sqlite::memory:'), new FixedClock(), 'nonces; DROP TABLE users');
    }

    public function worksOnATableOfAnotherName(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        WebhookSchema::create($pdo, 'main.d', 'main.n');
        $storage = new PdoNonceStorage($pdo, new FixedClock(), 'main.n');

        Assert::true($storage->add('n-1'));
        Assert::true($storage->has('n-1'));
        Assert::same($pdo->query('SELECT COUNT(*) FROM n')->fetchColumn(), 1);
    }

    public function addIsOneInsertThatWritesNothingOverAKnownNonce(): void
    {
        $pdo = $this->database();
        $storage = new PdoNonceStorage($pdo, new FixedClock('2026-03-05 21:07:09'));

        Assert::true($storage->add('n-1'));
        Assert::false($storage->add('n-1'));
        Assert::same($pdo->prepared, array_fill(0, 2, 'INSERT INTO "webhook_nonces" (nonce, created_at) VALUES (?, ?) ON CONFLICT ("nonce") DO NOTHING'));
        Assert::same($pdo->query('SELECT nonce, created_at FROM webhook_nonces')->fetchAll(\PDO::FETCH_NUM), [['n-1', '2026-03-05 21:07:09']]);
    }

    public function hasIsOneSelect(): void
    {
        $pdo = $this->database();
        $storage = new PdoNonceStorage($pdo, new FixedClock());

        Assert::false($storage->has('n-1'));
        Assert::same($pdo->prepared, ['SELECT 1 FROM "webhook_nonces" WHERE nonce = ?']);
    }

    public function onMysqlAddIsAPlainInsertAndADuplicateKeyErrorIsAKnownNonce(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoNonceStorage($pdo, new FixedClock());

        Assert::true($storage->add('n-1'));
        Assert::false($storage->add('n-1'));
        Assert::true($storage->add('n-2'));
        Assert::same($pdo->prepared[0], 'INSERT INTO `webhook_nonces` (nonce, created_at) VALUES (?, ?)');
    }

    #[DataProvider('driverProvider')]
    public function anotherFailureOfTheInsertReachesTheCaller(string $driver): void
    {
        $storage = new PdoNonceStorage(new SpyPdo($driver), new FixedClock());

        try {
            $storage->add('n-1');
            Assert::fail('A missing table must be the database\'s error');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('no such table');
        }
    }

    /**
     * Cut at the byte, `n\0b` would be refused as a replay of `n\0a`.
     */
    public function postgresqlRefusesANulByte(): void
    {
        $storage = new PdoNonceStorage($this->database('pgsql'), new FixedClock());

        foreach ([static fn(): bool => $storage->add("n\0a"), static fn(): bool => $storage->has("n\0a")] as $call) {
            try {
                $call();
                Assert::fail('The nonce would be cut at the NUL byte');
            } catch (\InvalidArgumentException $e) {
                Assert::same($e->getMessage(), 'PostgreSQL cannot hold a NUL byte in a text value');
            }
        }
    }

    public function otherDatabasesKeepANulByte(): void
    {
        $storage = new PdoNonceStorage($this->database(), new FixedClock());

        Assert::true($storage->add("n\0a"));
        Assert::true($storage->add("n\0b"));
    }

    /**
     * Read as "already there", a refused insert would reject a first request.
     */
    public function aStatementTheDriverSilentlyRefusedIsAnError(): void
    {
        $pdo = $this->database('pgsql');
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [SilentStatement::class]);

        Expect::exception(\PDOException::class)->withMessage('The driver did not execute the statement');

        (new PdoNonceStorage($pdo, new FixedClock()))->add("n-\xFF");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function driverProvider(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'mysql' => ['mysql'];
        yield 'pgsql' => ['pgsql'];
    }

    public function theClockMayShowAnyTimeZone(): void
    {
        $clock = new class implements \Psr\Clock\ClockInterface {
            #[\Override]
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-01-01 03:00:00', new \DateTimeZone('Europe/Moscow'));
            }
        };
        $pdo = $this->database();

        (new PdoNonceStorage($pdo, $clock))->add('n-1');

        Assert::same($pdo->query('SELECT created_at FROM webhook_nonces')->fetchColumn(), '2026-01-01 00:00:00');
    }

    public function deletesTheNoncesAddedBeforeAMoment(): void
    {
        $clock = new FixedClock('2026-01-01 00:00:00');
        $pdo = $this->database();
        $storage = new PdoNonceStorage($pdo, $clock);
        $storage->add('n-old');
        $clock->moveTo('2026-01-01 00:10:00');
        $storage->add('n-edge');
        $clock->moveTo('2026-01-01 00:20:00');
        $storage->add('n-new');

        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:00:00 UTC')), 0);
        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-01 03:10:00', new \DateTimeZone('Europe/Moscow'))), 1);
        Assert::same([$storage->has('n-old'), $storage->has('n-edge'), $storage->has('n-new')], [false, true, true]);
        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-01 01:00:00 UTC')), 2);
        Assert::same($pdo->preparedWith('DELETE')[0], 'DELETE FROM "webhook_nonces" WHERE created_at < ?');
    }

    private function database(string $driver = 'sqlite'): SpyPdo
    {
        $pdo = new SpyPdo($driver);

        foreach (WebhookSchema::forDriver('sqlite') as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
    }
}
