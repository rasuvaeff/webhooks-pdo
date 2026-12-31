<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests;

use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\WebhooksPdo\Exception\InvalidDeliveryRowException;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\Tests\Support\SilentStatement;
use Rasuvaeff\WebhooksPdo\Tests\Support\SpyPdo;
use Rasuvaeff\WebhooksPdo\WebhookSchema;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

/**
 * What the contract scenarios do not see: the constructor's refusals, the
 * statements a call costs, the transaction of a claim, and a rival taking
 * the rows a claim has just chosen.
 */
#[Test]
#[Covers(PdoWebhookDeliveryStorage::class)]
final class PdoWebhookDeliveryStorageTest
{
    private const string CLAIMABLE = 'status = ? AND (claimed_at IS NULL OR claimed_at <= ?)';

    public function refusesAConnectionThatDoesNotThrow(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        Expect::exception(\InvalidArgumentException::class)->withMessage('The PDO connection must use PDO::ERRMODE_EXCEPTION');

        new PdoWebhookDeliveryStorage($pdo);
    }

    public function refusesAConnectionThatOnlyWarns(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);

        Expect::exception(\InvalidArgumentException::class);

        new PdoWebhookDeliveryStorage($pdo);
    }

    public function refusesAnInvalidTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "d; DROP TABLE users"');

        new PdoWebhookDeliveryStorage(new \PDO('sqlite::memory:'), 'd; DROP TABLE users');
    }

    public function worksOnATableOfAnotherName(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        WebhookSchema::create($pdo, 'main.d', 'main.n');
        $storage = new PdoWebhookDeliveryStorage($pdo, 'main.d');

        $storage->save($this->delivery('d-1'));

        Assert::same($storage->getById('d-1')?->getEventId(), 'evt-1');
        Assert::same($pdo->query('SELECT COUNT(*) FROM d')->fetchColumn(), 1);
    }

    public function aSaveWithoutATokenIsOneUpsertThatLeavesIdAndStatus(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);

        $storage->save($this->delivery('d-1'));

        Assert::same($pdo->prepared, [
            'INSERT INTO "webhook_deliveries" (id, status, event_id, event_type, endpoint_url, created_at, attempts, last_attempt_at, last_error)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON CONFLICT ("id") DO UPDATE SET "event_id" = excluded."event_id", "event_type" = excluded."event_type",'
            . ' "endpoint_url" = excluded."endpoint_url", "created_at" = excluded."created_at", "attempts" = excluded."attempts",'
            . ' "last_attempt_at" = excluded."last_attempt_at", "last_error" = excluded."last_error"',
        ]);
        Assert::same(
            $pdo->query('SELECT id, status, event_id, event_type, endpoint_url, created_at, attempts, last_attempt_at, last_error, claimed_at, claimed_by FROM webhook_deliveries')->fetch(\PDO::FETCH_NUM),
            ['d-1', 'pending', 'evt-1', 'order.created', 'https://example.com/hook', '2026-01-01 00:00:00', 0, null, null, null, null],
        );
    }

    public function onMysqlTheUpsertUsesTheDuplicateKeyForm(): void
    {
        $pdo = new SpyPdo('mysql');
        $pdo->before = static function (): void {
            throw new \RuntimeException('stop before the statement reaches SQLite');
        };

        try {
            (new PdoWebhookDeliveryStorage($pdo))->save($this->delivery('d-1'));
        } catch (\RuntimeException) {
        }

        Assert::same($pdo->prepared, [
            'INSERT INTO `webhook_deliveries` (id, status, event_id, event_type, endpoint_url, created_at, attempts, last_attempt_at, last_error)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE `event_id` = VALUES(`event_id`), `event_type` = VALUES(`event_type`),'
            . ' `endpoint_url` = VALUES(`endpoint_url`), `created_at` = VALUES(`created_at`), `attempts` = VALUES(`attempts`),'
            . ' `last_attempt_at` = VALUES(`last_attempt_at`), `last_error` = VALUES(`last_error`)',
        ]);
    }

    public function aSaveOfAClaimedCopyIsOneUpdateUnderItsToken(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $claimed = $storage->claimReady($this->now(), [], 5)[0];
        $pdo->prepared = [];

        $storage->save($claimed->withAttempt($this->now(), 'HTTP 503'));

        Assert::same($pdo->prepared, [
            'UPDATE "webhook_deliveries" SET event_id = ?, event_type = ?, endpoint_url = ?, created_at = ?, attempts = ?, last_attempt_at = ?, last_error = ?'
            . ' WHERE id = ? AND claimed_by = ?',
        ]);
        Assert::same($pdo->query('SELECT attempts, last_attempt_at, last_error FROM webhook_deliveries')->fetch(\PDO::FETCH_NUM), [1, '2026-01-01 01:00:00', 'HTTP 503']);
    }

    /**
     * MySQL counts the rows an UPDATE changed, not the rows it matched. The
     * same copy saved twice changes nothing the second time and still landed,
     * so the count alone would answer `false`: the lease is looked up then,
     * and only then.
     */
    public function onMysqlASaveThatChangesNothingStillLandsWhileTheLeaseHolds(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $pdo->exec("INSERT INTO webhook_deliveries (id, status, event_id, event_type, endpoint_url, created_at, attempts) VALUES ('d-1', 'pending', 'evt-1', 'order.created', 'https://example.com/hook', '2026-01-01 00:00:00', 0)");
        $claimed = $storage->claimReady($this->now(), [], 5)[0];
        $attempted = $claimed->withAttempt($this->now(), 'HTTP 503');

        $pdo->prepared = [];
        Assert::true($storage->save($attempted));
        // the row changed: the count answered, nothing was looked up
        Assert::same(\count($pdo->preparedWith('SELECT')), 0);

        Assert::true($storage->save($attempted));
        Assert::same($pdo->preparedWith('SELECT'), ['SELECT 1 FROM `webhook_deliveries` WHERE id = ? AND claimed_by = ?']);

        // the lease is gone: nothing changes and nothing is found
        $pdo->exec("UPDATE webhook_deliveries SET claimed_by = 'another', claimed_at = '2026-01-01 02:00:00'");
        Assert::false($storage->save($attempted));
        Assert::false($storage->save($claimed->withAttempt($this->now(), 'late')));
        Assert::same($pdo->query('SELECT last_error FROM webhook_deliveries')->fetchColumn(), 'HTTP 503');
    }

    /**
     * Every write says whether it landed: a row was written, or the storage
     * dropped the write.
     */
    public function everyWriteAnswersWhetherItLanded(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);

        Assert::true($storage->save($this->delivery('d-1')));
        Assert::true($storage->save($this->delivery('d-2')));
        // a copy without a token is always written, also over a stored delivery
        Assert::true($storage->save($this->delivery('d-1')));
        // a copy under a lease nobody holds, for a delivery nobody stored
        Assert::false($storage->save($this->delivery('d-ghost')->withClaimToken('no-such-lease')));
        Assert::false($storage->save($this->delivery('d-1')->withClaimToken('no-such-lease')));

        Assert::true($storage->markDelivered($this->delivery('d-1')));
        Assert::false($storage->markDelivered($this->delivery('d-1')));
        Assert::false($storage->markFailed($this->delivery('d-1')));
        Assert::true($storage->markFailed($this->delivery('d-2')));
        Assert::false($storage->markFailed($this->delivery('d-ghost')));
        Assert::false($storage->markDelivered($this->delivery('d-ghost')));
    }

    public function outcomesAndTheReleaseAreOneGuardedUpdateEach(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $plain = $this->delivery('d-1');
        $claimed = $plain->withClaimToken('lease-1');

        $storage->markDelivered($plain);
        $storage->markFailed($claimed);
        $storage->releaseClaim($plain);
        $storage->releaseClaim($claimed);
        $storage->getById('d-1');
        $storage->findPending(7);

        $finish = 'UPDATE "webhook_deliveries" SET status = ?, claimed_at = NULL, claimed_by = NULL, attempts = ?, last_attempt_at = ?, last_error = ? WHERE id = ? AND status = ?';
        $release = 'UPDATE "webhook_deliveries" SET claimed_at = NULL, claimed_by = NULL WHERE id = ? AND status = ? AND claimed_at IS NOT NULL';
        $columns = 'id, event_id, event_type, endpoint_url, status, created_at, attempts, last_attempt_at, last_error';

        Assert::same($pdo->prepared, [
            $finish,
            $finish . ' AND claimed_by = ?',
            $release,
            $release . ' AND claimed_by = ?',
            'SELECT ' . $columns . ' FROM "webhook_deliveries" WHERE id = ?',
            'SELECT ' . $columns . ' FROM "webhook_deliveries" WHERE status = ? ORDER BY created_at ASC, id ASC LIMIT 7',
        ]);
    }

    public function aNonPositiveLimitAsksForNothing(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $pdo->prepared = [];
        $pdo->executed = [];

        Assert::same($storage->findPending(0), []);
        Assert::same($storage->findPending(-1), []);
        Assert::same($storage->claimReady($this->now(), [], 5, 300, 0), []);
        Assert::same($storage->claimReady($this->now(), [], 5, 300, -1), []);
        Assert::same([$pdo->prepared, $pdo->executed], [[], []]);

        Assert::count($storage->findPending(1), 1);
        Assert::count($storage->claimReady($this->now(), [], 5, 300, 1), 1);
    }

    public function anIdlePollIsOneSelect(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);

        Assert::same($storage->claimReady($this->now(), [], 5), []);
        Assert::same($pdo->prepared, ['SELECT id FROM "webhook_deliveries" WHERE ' . self::CLAIMABLE . ' ORDER BY created_at ASC, id ASC LIMIT 100']);
    }

    public function aClaimIsASelectAnUpdateUnderTheSameConditionAndAReadBack(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $storage->save($this->delivery('d-2'));
        $pdo->prepared = [];
        $pdo->executed = [];
        $inside = [];
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$inside): void {
            $inside[] = $pdo->inTransaction();
        };

        $claimed = $storage->claimReady($this->now(), [], 5, 300, 5);

        Assert::count($claimed, 2);
        Assert::same($pdo->prepared, [
            'SELECT id FROM "webhook_deliveries" WHERE ' . self::CLAIMABLE . ' ORDER BY created_at ASC, id ASC LIMIT 5',
            'UPDATE "webhook_deliveries" SET claimed_at = ?, claimed_by = ? WHERE id IN (?, ?) AND ' . self::CLAIMABLE,
            'SELECT id, event_id, event_type, endpoint_url, status, created_at, attempts, last_attempt_at, last_error FROM "webhook_deliveries"'
            . ' WHERE claimed_by = ? ORDER BY created_at ASC, id ASC',
        ]);
        Assert::same([$inside, $pdo->executed], [[false, false, false], []]);
        Assert::same(preg_match('/^[0-9a-f]{32}\z/', (string) $claimed[0]->getClaimToken()), 1);
        Assert::same($claimed[0]->getClaimToken(), $claimed[1]->getClaimToken());
        Assert::same(
            $pdo->query('SELECT status, claimed_at, claimed_by FROM webhook_deliveries ORDER BY id')->fetchAll(\PDO::FETCH_NUM),
            array_fill(0, 2, ['pending', '2026-01-01 01:00:00', $claimed[0]->getClaimToken()]),
        );
    }

    public function theReadyConditionNamesEveryThresholdFromTheHighestDown(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        // not sorted on purpose: a map built by hand must give the same query
        $thresholds = [
            3 => new \DateTimeImmutable('2026-01-01 00:50:00 UTC'),
            1 => new \DateTimeImmutable('2026-01-01 00:59:00 UTC'),
            2 => new \DateTimeImmutable('2026-01-01 00:55:00 UTC'),
        ];
        $rows = [
            ['d-1-ready', 1, '2026-01-01 00:59:00'],
            ['d-1-waiting', 1, '2026-01-01 00:59:01'],
            ['d-2-ready', 2, '2026-01-01 00:55:00'],
            ['d-2-waiting', 2, '2026-01-01 00:59:00'],
            ['d-3-ready', 3, '2026-01-01 00:50:00'],
            ['d-3-waiting', 3, '2026-01-01 00:55:00'],
            ['d-4-ready', 4, '2026-01-01 00:50:00'],
            ['d-4-waiting', 4, '2026-01-01 00:50:01'],
            ['d-9-exhausted', 9, '2026-01-01 00:59:59'],
        ];

        foreach ($rows as $i => [$id, $attempts, $lastAttemptAt]) {
            $storage->save(new WebhookDelivery($id, 'evt-1', 'order.created', 'https://example.com/hook', WebhookDeliveryStatus::Pending, new \DateTimeImmutable(sprintf('2026-01-01 00:00:%02d UTC', $i)), $attempts, new \DateTimeImmutable($lastAttemptAt . ' UTC')));
        }

        $pdo->prepared = [];
        $claimed = $storage->claimReady($this->now(), $thresholds, 9);

        Assert::same(array_map(static fn(WebhookDelivery $delivery): string => $delivery->getId(), $claimed), ['d-1-ready', 'd-2-ready', 'd-3-ready', 'd-4-ready', 'd-9-exhausted']);
        Assert::same(
            $pdo->prepared[0],
            'SELECT id FROM "webhook_deliveries" WHERE ' . self::CLAIMABLE
            . ' AND (last_attempt_at IS NULL OR attempts < ? OR attempts >= ?'
            . ' OR (attempts >= ? AND last_attempt_at <= ?)'
            . ' OR (attempts >= ? AND last_attempt_at <= ? AND attempts < ?)'
            . ' OR (attempts >= ? AND last_attempt_at <= ? AND attempts < ?))'
            . ' ORDER BY created_at ASC, id ASC LIMIT 100',
        );
    }

    public function onSqliteAClaimRunsInItsOwnImmediateTransaction(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $pdo->executed = [];

        Assert::count($storage->claimReady($this->now(), [], 5), 1);
        Assert::same($pdo->executed, ['BEGIN IMMEDIATE', 'COMMIT']);

        // an idle poll ends its transaction as well
        Assert::same($storage->claimReady($this->now(), [], 5), []);
        Assert::same($pdo->executed, ['BEGIN IMMEDIATE', 'COMMIT', 'BEGIN IMMEDIATE', 'COMMIT']);
        Assert::false($pdo->inTransaction());
    }

    public function aClaimInsideTheCallersTransactionIsTheCallersToCommit(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));

        $pdo->beginTransaction();
        $pdo->executed = [];
        Assert::count($storage->claimReady($this->now(), [], 5), 1);
        Assert::same($pdo->executed, []);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();

        Assert::count($storage->claimReady($this->now(), [], 5), 1);
    }

    public function aClaimThatFailsRollsItsTransactionBackAndRethrows(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $pdo->executed = [];
        $pdo->before = static function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE')) {
                throw new \RuntimeException('The connection is gone');
            }
        };

        try {
            $storage->claimReady($this->now(), [], 5);
            Assert::fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'The connection is gone');
        }

        Assert::same($pdo->executed, ['BEGIN IMMEDIATE', 'ROLLBACK']);
        $pdo->before = null;
        Assert::count($storage->claimReady($this->now(), [], 5), 1);
    }

    public function aClaimChoosesAgainWhenARivalTookEveryCandidate(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $this->saveMany($storage, 10);
        $this->letARivalTakeTheHead($pdo, times: 4);

        $claimed = $storage->claimReady($this->now(), [], 5, 300, 1);

        Assert::same(array_map(static fn(WebhookDelivery $delivery): string => $delivery->getId(), $claimed), ['d-04']);
        Assert::count($pdo->preparedWith('SELECT id FROM'), 5);
    }

    public function aClaimOutlastsManyRivalsButNotForEver(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $this->saveMany($storage, 300);
        $this->letARivalTakeTheHead($pdo, times: 99);

        Assert::count($storage->claimReady($this->now(), [], 5, 300, 1), 1);

        $this->letARivalTakeTheHead($pdo, times: 200);
        $pdo->prepared = [];

        Assert::same($storage->claimReady($this->now(), [], 5, 300, 1), []);
        Assert::count($pdo->preparedWith('SELECT id FROM'), 100);
    }

    /**
     * Under REPEATABLE READ the snapshot of the caller's transaction shows the
     * same rows in every round.
     */
    public function insideTheCallersTransactionAClaimGivesUpAfterFiveLostRounds(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $this->saveMany($storage, 10);
        $this->letARivalTakeTheHead($pdo, times: 5);
        $pdo->beginTransaction();

        Assert::same($storage->claimReady($this->now(), [], 5, 300, 1), []);
        Assert::count($pdo->preparedWith('SELECT id FROM'), 5);
        $pdo->rollBack();
    }

    /**
     * SQLite refuses a COMMIT while another connection reads and leaves the
     * transaction open. Everything the process wrote afterwards was lost.
     */
    public function aRefusedCommitLeavesNoTransactionOpen(): void
    {
        $file = sys_get_temp_dir() . '/webhooks-pdo-commit-' . getmypid() . '.sqlite';
        @unlink($file);
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_TIMEOUT => 0]);
        WebhookSchema::create($pdo);
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $reader = new \PDO('sqlite:' . $file);
        $open = $reader->query('SELECT id FROM webhook_deliveries');
        $open->fetch();

        try {
            $storage->claimReady($this->now(), [], 5);
            Assert::fail('The commit must be refused');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('locked');
        }

        $open->closeCursor();
        $storage->save($this->delivery('d-2'));

        Assert::same((int) $reader->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn(), 2);
        unlink($file);
    }

    public function aFailedRollbackDoesNotReplaceTheFailure(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $pdo->before = static function (): void {
            throw new \PDOException('database or disk is full');
        };
        $pdo->beforeExec = static function (string $sql): void {
            if ($sql === 'ROLLBACK') {
                throw new \PDOException('cannot rollback - no transaction is active');
            }
        };

        Expect::exception(\PDOException::class)->withMessage('database or disk is full');

        $storage->claimReady($this->now(), [], 5);
    }

    public function postgresqlRefusesANulByteInEveryValueButTheError(): void
    {
        $storage = new PdoWebhookDeliveryStorage($this->database('pgsql'));

        try {
            $storage->save($this->delivery("d\0-1"));
            Assert::fail('The value would be cut at the NUL byte');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'PostgreSQL cannot hold a NUL byte in a text value');
        }

        $storage->save($this->delivery('d-1')->withAttempt($this->now(), "a\0b"));

        Assert::same($storage->getById('d-1')?->getLastError(), "a\u{FFFD}b");
    }

    /**
     * The receiver's answer quoted in the error must not refuse the outcome.
     */
    public function anErrorTextTheDatabaseCannotHoldIsRepaired(): void
    {
        $storage = new PdoWebhookDeliveryStorage($this->database('pgsql'));
        $storage->save($this->delivery('d-1'));
        $claimed = $storage->claimReady($this->now(), [], 5)[0]->withAttempt($this->now(), "cut \xD0");

        Assert::true($storage->save($claimed));
        Assert::same($storage->getById('d-1')?->getLastError(), "cut \u{FFFD}");
        Assert::true($storage->markFailed($claimed));
        Assert::same($storage->getById('d-1')?->getLastError(), "cut \u{FFFD}");
    }

    public function aStatementTheDriverSilentlyRefusedIsAnError(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [SilentStatement::class]);

        Expect::exception(\PDOException::class)->withMessage('The driver did not execute the statement');

        $storage->save($this->delivery('d-1'));
    }

    public function aClaimKeepsWhatItWonWhenARivalTookOnlyAPart(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $this->saveMany($storage, 10);
        $this->letARivalTakeTheHead($pdo, times: 1);

        $claimed = $storage->claimReady($this->now(), [], 5, 300, 3);

        Assert::same(array_map(static fn(WebhookDelivery $delivery): string => $delivery->getId(), $claimed), ['d-01', 'd-02']);
        Assert::count($pdo->preparedWith('SELECT id FROM'), 1);
    }

    public function momentsAreStoredAsSecondsInUtc(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $moscow = new \DateTimeZone('Europe/Moscow');
        $delivery = new WebhookDelivery('d-1', 'evt-1', 'order.created', 'https://example.com/hook', WebhookDeliveryStatus::Pending, new \DateTimeImmutable('2026-01-01 03:00:00', $moscow));

        $storage->save($delivery->withAttempt(new \DateTimeImmutable('2026-01-01 03:05:00.9', $moscow)));
        $storage->claimReady(new \DateTimeImmutable('2026-01-01 04:00:00', $moscow), [], 5);

        Assert::same(
            $pdo->query('SELECT created_at, last_attempt_at, claimed_at FROM webhook_deliveries')->fetch(\PDO::FETCH_NUM),
            ['2026-01-01 00:00:00', '2026-01-01 00:05:00', '2026-01-01 01:00:00'],
        );
    }

    public function theLeaseExpiryIsCountedFromTheGivenMoment(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $storage->claimReady($this->now(), [], 5, 60);

        Assert::same($storage->claimReady($this->now()->modify('+59 seconds'), [], 5, 60), []);
        Assert::count($storage->claimReady($this->now()->modify('+59 seconds'), [], 5, 59), 1);
    }

    public function deletesFinishedDeliveriesByAge(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);

        foreach ([['p-old', WebhookDeliveryStatus::Pending, 0], ['d-old', WebhookDeliveryStatus::Delivered, 0], ['f-old', WebhookDeliveryStatus::Failed, 0], ['d-new', WebhookDeliveryStatus::Delivered, 600], ['f-new', WebhookDeliveryStatus::Failed, 600]] as [$id, $status, $age]) {
            $storage->save(new WebhookDelivery($id, 'evt-1', 'order.created', 'https://example.com/hook', $status, (new \DateTimeImmutable('2026-01-01 00:00:00 UTC'))->modify("+{$age} seconds")));
        }

        $pdo->prepared = [];

        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:00:00 UTC')), 0);
        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-01 00:10:00 UTC'), WebhookDeliveryStatus::Failed), 1);
        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-01 03:10:00', new \DateTimeZone('Europe/Moscow'))), 1);
        Assert::same($pdo->prepared, [
            'DELETE FROM "webhook_deliveries" WHERE status IN (?, ?) AND created_at < ?',
            'DELETE FROM "webhook_deliveries" WHERE status IN (?) AND created_at < ?',
            'DELETE FROM "webhook_deliveries" WHERE status IN (?, ?) AND created_at < ?',
        ]);
        Assert::same($pdo->query('SELECT id FROM webhook_deliveries ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN), ['d-new', 'f-new', 'p-old']);
        Assert::same($storage->deleteOlderThan(new \DateTimeImmutable('2026-01-02 00:00:00 UTC'), WebhookDeliveryStatus::Pending, WebhookDeliveryStatus::Delivered), 2);
    }

    public function aRowThatIsNotADeliveryIsRejected(): void
    {
        $pdo = $this->database();
        $storage = new PdoWebhookDeliveryStorage($pdo);
        $storage->save($this->delivery('d-1'));
        $pdo->exec("UPDATE webhook_deliveries SET status = 'sending'");

        Expect::exception(InvalidDeliveryRowException::class)->withMessage('Invalid webhook delivery status "sending"');

        $storage->getById('d-1');
    }

    /**
     * Before each of the next `$times` claiming `UPDATE`s, a rival claims the
     * delivery at the head of the queue.
     */
    private function letARivalTakeTheHead(SpyPdo $pdo, int $times): void
    {
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$times): void {
            if ($times < 1 || !str_contains($sql, 'SET claimed_at = ?, claimed_by = ?')) {
                return;
            }

            --$times;
            $pdo->exec(
                "UPDATE webhook_deliveries SET claimed_by = 'rival', claimed_at = '2026-01-01 01:00:00'"
                . ' WHERE id = (SELECT id FROM webhook_deliveries WHERE claimed_by IS NULL ORDER BY created_at ASC, id ASC LIMIT 1)',
            );
        };
    }

    private function saveMany(PdoWebhookDeliveryStorage $storage, int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $storage->save($this->delivery(sprintf('d-%02d', $i)));
        }
    }

    /**
     * Empty tables on SQLite, behind a connection that names the given driver.
     */
    private function database(string $driver = 'sqlite'): SpyPdo
    {
        $pdo = new SpyPdo($driver);

        foreach (WebhookSchema::forDriver('sqlite') as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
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
