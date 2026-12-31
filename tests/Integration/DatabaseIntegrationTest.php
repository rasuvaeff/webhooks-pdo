<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Integration;

use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\Tests\Support\FixedClock;
use Rasuvaeff\WebhooksPdo\Tests\Support\TestDatabase;
use Rasuvaeff\WebhooksTesting\DeliveryStorageScenario;
use Rasuvaeff\WebhooksTesting\NonceStorageScenario;
use Rasuvaeff\WebhooksTesting\StorageContract;
use Testo\Assert;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The storages on a live database: the contracts, the caller's transaction,
 * and several processes working on the same rows at the same instant.
 * `WEBHOOKS_TEST_DB` selects MySQL, MariaDB or PostgreSQL; without it the
 * suite runs on a SQLite file.
 */
#[Test]
#[CoversNothing]
final class DatabaseIntegrationTest
{
    private const int CONTENDERS = 4;

    private const int DELIVERIES = 1200;

    private const int NONCES = 400;

    #[ExpectNoAssertions]
    #[DataProvider('deliveryProvider')]
    public function theDeliveryStorageMeetsTheContract(DeliveryStorageScenario $scenario): void
    {
        $scenario->run(static fn(): PdoWebhookDeliveryStorage => new PdoWebhookDeliveryStorage(TestDatabase::fresh()));
    }

    #[ExpectNoAssertions]
    #[DataProvider('nonceProvider')]
    public function theNonceStorageMeetsTheContract(NonceStorageScenario $scenario): void
    {
        $scenario->run(static fn(): PdoNonceStorage => new PdoNonceStorage(TestDatabase::fresh(), new FixedClock()));
    }

    /**
     * @return iterable<string, array{DeliveryStorageScenario}>
     */
    public static function deliveryProvider(): iterable
    {
        foreach (StorageContract::deliveryScenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    /**
     * @return iterable<string, array{NonceStorageScenario}>
     */
    public static function nonceProvider(): iterable
    {
        foreach (StorageContract::nonceScenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    public function schemaQualifiedTablesWork(): void
    {
        $schema = match (TestDatabase::name()) {
            'pgsql' => 'public',
            'sqlite' => 'main',
            default => 'webhooks',
        };
        $pdo = TestDatabase::fresh($schema . '.deliveries_qualified', $schema . '.nonces_qualified');
        $deliveries = new PdoWebhookDeliveryStorage($pdo, $schema . '.deliveries_qualified');
        $nonces = new PdoNonceStorage($pdo, new FixedClock(), $schema . '.nonces_qualified');

        $deliveries->save($this->delivery('d-1'));

        Assert::same($deliveries->getById('d-1')?->getEventId(), 'evt-1');
        Assert::true($nonces->add('n-1'));
        Assert::false($nonces->add('n-1'));
    }

    /**
     * On PostgreSQL a statement that fails aborts the whole transaction, so a
     * refused nonce must not be a failed statement.
     */
    public function aRefusedNonceLeavesTheCallersTransactionUsable(): void
    {
        $pdo = TestDatabase::fresh();
        $nonces = new PdoNonceStorage($pdo, new FixedClock());
        $deliveries = new PdoWebhookDeliveryStorage($pdo);

        $pdo->beginTransaction();
        Assert::true($nonces->add('n-1'));
        Assert::false($nonces->add('n-1'));
        Assert::true($nonces->has('n-1'));
        $deliveries->save($this->delivery('d-1'));
        $pdo->commit();

        Assert::true($nonces->has('n-1'));
        Assert::same($deliveries->getById('d-1')?->getStatus(), WebhookDeliveryStatus::Pending);
    }

    public function whatWasWrittenRollsBackWithTheCallersTransaction(): void
    {
        $pdo = TestDatabase::fresh();
        $nonces = new PdoNonceStorage($pdo, new FixedClock());
        $deliveries = new PdoWebhookDeliveryStorage($pdo);
        $deliveries->save($this->delivery('d-kept'));

        $pdo->beginTransaction();
        $nonces->add('n-1');
        $deliveries->save($this->delivery('d-lost'));
        $claimed = $deliveries->claimReady($this->now(), [], 5);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();

        Assert::count($claimed, 2);
        Assert::false($nonces->has('n-1'));
        Assert::null($deliveries->getById('d-lost'));
        Assert::count($deliveries->claimReady($this->now(), [], 5), 1);
    }

    public function oldRowsAreDeletedByAge(): void
    {
        $pdo = TestDatabase::fresh();
        $clock = new FixedClock('2026-01-01 00:00:00');
        $nonces = new PdoNonceStorage($pdo, $clock);
        $deliveries = new PdoWebhookDeliveryStorage($pdo);

        $nonces->add('n-old');
        $clock->moveTo('2026-01-01 00:10:00');
        $nonces->add('n-new');

        Assert::same($nonces->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:00:00 UTC')), 0);
        Assert::same($nonces->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:10:00 UTC')), 1);
        Assert::same([$nonces->has('n-old'), $nonces->has('n-new')], [false, true]);

        foreach ([['d-pending', WebhookDeliveryStatus::Pending], ['d-delivered', WebhookDeliveryStatus::Delivered], ['d-failed', WebhookDeliveryStatus::Failed]] as [$id, $status]) {
            $deliveries->save($this->delivery($id)->withStatus($status));
        }

        Assert::same($deliveries->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:00:00 UTC')), 0);
        Assert::same($deliveries->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:00:01 UTC'), WebhookDeliveryStatus::Failed), 1);
        Assert::same($deliveries->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:00:01 UTC')), 1);
        Assert::same($deliveries->getById('d-pending')?->getStatus(), WebhookDeliveryStatus::Pending);
    }

    /**
     * Every worker claims until the queue is empty and delivers what it
     * took: each delivery goes to exactly one of them.
     */
    public function parallelWorkersNeverTakeADeliveryTwice(): void
    {
        $storage = new PdoWebhookDeliveryStorage(TestDatabase::fresh());
        $expected = [];

        for ($i = 0; $i < self::DELIVERIES; ++$i) {
            $expected[] = sprintf('d-%05d', $i);
            $storage->save($this->delivery(sprintf('d-%05d', $i)));
        }

        [$taken, $busy] = $this->contend('claim', '7');

        Assert::same($taken, $expected);
        // SQLite hands its one write lock back to the process that never sleeps,
        // so there a single worker may drain the queue while the rest wait
        Assert::true($busy > 1 || TestDatabase::name() === 'sqlite');
        Assert::count($storage->findPending(), 0);
    }

    /**
     * Every contender adds the same nonces at the same instant: each nonce is
     * accepted from exactly one of them.
     */
    public function aNonceAddedByManyAtOnceIsAcceptedOnce(): void
    {
        TestDatabase::fresh();
        $expected = [];

        for ($i = 0; $i < self::NONCES; ++$i) {
            $expected[] = sprintf('nonce-%04d', $i);
        }

        [$accepted, $winners] = $this->contend('nonce', (string) self::NONCES);

        Assert::same($accepted, $expected);
        Assert::true($winners > 1 || TestDatabase::name() === 'sqlite');
    }

    /**
     * @return array{list<string>, int} every line the contenders printed, sorted, and how many of them printed any
     */
    private function contend(string $mode, string $count): array
    {
        [$dsn, $user, $password] = TestDatabase::credentials();
        $startAt = (string) (microtime(as_float: true) + 1.5);
        $processes = [];
        $pipes = [];

        for ($contender = 0; $contender < self::CONTENDERS; ++$contender) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/worker.php', $mode, $dsn, $user ?? '', $password ?? '', $count, $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$contender],
            );
            Assert::true(\is_resource($process));
            $processes[$contender] = $process;
        }

        $lines = [];
        $busy = 0;

        foreach ($processes as $contender => $process) {
            $output = (string) stream_get_contents($pipes[$contender][1]);
            $errors = (string) stream_get_contents($pipes[$contender][2]);
            Assert::same([proc_close($process), $errors], [0, '']);

            $printed = $output === '' ? [] : explode("\n", trim($output));
            $busy += $printed === [] ? 0 : 1;
            array_push($lines, ...$printed);
        }

        sort($lines);

        return [$lines, $busy];
    }

    /**
     * A receiver's answer quoted in the error may hold anything; the outcome
     * has to land all the same.
     */
    #[DataProvider('awkwardErrorProvider')]
    public function anOutcomeLandsWhateverTheErrorTextHolds(string $error): void
    {
        $storage = new PdoWebhookDeliveryStorage(TestDatabase::fresh());
        $storage->save($this->delivery('d-1'));
        $claimed = $storage->claimReady($this->now(), [], 5)[0]->withAttempt($this->now(), $error);

        Assert::true($storage->save($claimed));
        Assert::true($storage->markFailed($claimed));
        Assert::string((string) $storage->getById('d-1')?->getLastError())->contains('HTTP 500');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function awkwardErrorProvider(): iterable
    {
        yield 'a character cut in half' => ["HTTP 500: \xD0"];
        yield 'longer than a text column of MySQL' => ['HTTP 500: ' . str_repeat('я', 40_000)];
        yield 'a NUL byte' => ["HTTP 500: a\0b"];
    }

    private function delivery(string $id): WebhookDelivery
    {
        return new WebhookDelivery(
            id: $id,
            eventId: 'evt-1',
            eventType: 'order.created',
            endpointUrl: 'https://example.com/hook',
            status: WebhookDeliveryStatus::Pending,
            createdAt: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-01 01:00:00', new \DateTimeZone('UTC'));
    }
}
