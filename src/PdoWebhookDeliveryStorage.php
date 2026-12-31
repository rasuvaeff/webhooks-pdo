<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo;

use DateTimeImmutable;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\Internal\DeliveryRowMapper;
use Rasuvaeff\WebhooksPdo\Internal\Dialect;
use Rasuvaeff\WebhooksPdo\Internal\Dialects;
use Rasuvaeff\WebhooksPdo\Internal\TableName;

/**
 * {@see WebhookDeliveryStorage} over a plain `\PDO`: SQLite, MySQL, MariaDB
 * and PostgreSQL.
 *
 * A claim writes a lease — `claimed_at` and a random token in `claimed_by` —
 * and nothing else: a claimed delivery stays `pending`. Every write of a copy
 * that carries a token puts the token into its `WHERE`, so a worker whose
 * lease another worker has taken over changes nothing. A copy without a
 * token is not fenced.
 *
 * The status is written by {@see self::markDelivered()} and
 * {@see self::markFailed()} only, under `status = 'pending'`;
 * {@see self::save()} never touches it on a row that exists.
 *
 * The storage opens no connection, changes no attribute of the connection,
 * and requires `PDO::ERRMODE_EXCEPTION` — under any other mode a failed
 * statement would read as "nothing matched". It never ends a transaction of
 * the caller.
 *
 * @api
 */
final readonly class PdoWebhookDeliveryStorage implements WebhookDeliveryStorage
{
    /**
     * What a delivery is: written once, when it is created.
     */
    private const array IDENTITY_COLUMNS = ['id', 'status'];

    /**
     * What {@see self::save()} writes on a row that already exists: everything
     * but the id and the status.
     */
    private const array SAVED_COLUMNS = [
        'event_id',
        'event_type',
        'endpoint_url',
        'created_at',
        'attempts',
        'last_attempt_at',
        'last_error',
    ];

    private const string READ_COLUMNS = 'id, event_id, event_type, endpoint_url, status, created_at, attempts, last_attempt_at, last_error';

    private const string QUEUE_ORDER = 'ORDER BY created_at ASC, id ASC';

    /**
     * How many times {@see self::claimReady()} chooses candidates before it
     * gives up on a queue where rivals take every one of them first.
     */
    private const int CLAIM_ROUNDS = 100;

    /** The same inside the caller's transaction, where the snapshot may stand still. */
    private const int CLAIM_ROUNDS_IN_A_TRANSACTION = 5;

    private const int TOKEN_BYTES = 16;

    private Dialect $dialect;

    private DeliveryRowMapper $mapper;

    private string $table;

    /**
     * @param \PDO $pdo the application's connection
     *
     * @throws \InvalidArgumentException when the table name is not a valid
     *                                   identifier, the driver is not supported,
     *                                   or the connection does not throw on errors
     */
    public function __construct(
        private \PDO $pdo,
        string $table = 'webhook_deliveries',
    ) {
        $this->dialect = Dialects::forConnection($pdo);
        $this->table = $this->dialect->quoteTable(new TableName($table));
        $this->mapper = new DeliveryRowMapper();

        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \InvalidArgumentException('The PDO connection must use PDO::ERRMODE_EXCEPTION');
        }
    }

    /**
     * A copy without a token is an upsert that leaves the status and the
     * lease of an existing row alone. A claimed copy is an `UPDATE` under its
     * token: it never creates a row, and it writes nothing once the lease is
     * another worker's, was released, or the delivery was finished.
     */
    #[\Override]
    public function save(WebhookDelivery $delivery): bool
    {
        $token = $delivery->getClaimToken();
        $saved = [
            $delivery->getEventId(),
            $delivery->getEventType(),
            $delivery->getEndpointUrl(),
            $this->mapper->format($delivery->getCreatedAt()),
            $delivery->getAttempts(),
            $this->moment($delivery->getLastAttemptAt()),
            $this->errorText($delivery),
        ];

        if ($token !== null) {
            $changed = $this->run(
                sprintf('UPDATE %s SET %s WHERE id = ? AND claimed_by = ?', $this->table, $this->assignments(self::SAVED_COLUMNS)),
                [...$saved, $delivery->getId(), $token],
            );

            // MySQL and MariaDB count the rows an UPDATE changed, not the ones
            // it matched: the same copy saved twice changes nothing and still
            // landed. Only then is the lease looked up.
            return $changed > 0 || $this->holdsLease($delivery->getId(), $token);
        }

        $columns = [...self::IDENTITY_COLUMNS, ...self::SAVED_COLUMNS];

        $this->run(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s) %s',
                $this->table,
                implode(', ', $columns),
                $this->placeholders(\count($columns)),
                $this->dialect->upsertClause(self::SAVED_COLUMNS),
            ),
            [$delivery->getId(), $delivery->getStatus()->value, ...$saved],
        );

        return true;
    }

    private function holdsLease(string $id, string $token): bool
    {
        $statement = $this->execute(sprintf('SELECT 1 FROM %s WHERE id = ? AND claimed_by = ?', $this->table), [$id, $token]);

        return $statement->fetchColumn() !== false;
    }

    #[\Override]
    public function findPending(int $limit = 100): array
    {
        if ($limit < 1) {
            return [];
        }

        return $this->deliveries(
            sprintf('SELECT %s FROM %s WHERE status = ? %s LIMIT %d', self::READ_COLUMNS, $this->table, self::QUEUE_ORDER, $limit),
            [WebhookDeliveryStatus::Pending->value],
        );
    }

    /**
     * Selects the candidate ids, writes a lease with a fresh token on those
     * that are still claimable, and reads back what the token now marks. The
     * `UPDATE` repeats the whole condition, so it decides who got a row and
     * two workers never share one. When a rival took every candidate, the
     * selection is repeated, up to 100 times: an empty answer means nothing
     * was ready, not that the race was lost. Inside the caller's transaction
     * it is repeated up to five times, and there an empty answer may mean
     * either.
     *
     * On MySQL, MariaDB and PostgreSQL the three statements run without a
     * transaction. On SQLite, which locks the whole database, they run in a
     * `BEGIN IMMEDIATE` transaction unless the caller has one open, so
     * workers wait for each other instead of racing for the same rows.
     */
    #[\Override]
    public function claimReady(
        DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        int $leaseSeconds = 300,
        int $limit = 100,
    ): array {
        if ($limit < 1) {
            return [];
        }

        [$claimable, $parameters] = $this->claimable(
            readyThresholds: $readyThresholds,
            maxAttempts: $maxAttempts,
            leaseExpiry: $this->mapper->format($now->modify(sprintf('-%d seconds', $leaseSeconds))),
        );
        $select = sprintf('SELECT id FROM %s WHERE %s %s LIMIT %d', $this->table, $claimable, self::QUEUE_ORDER, $limit);
        $claimedAt = $this->mapper->format($now);

        // inside the caller's transaction the snapshot may never change, and
        // repeating is pointless after a few rounds
        $rounds = $this->pdo->inTransaction() ? self::CLAIM_ROUNDS_IN_A_TRANSACTION : self::CLAIM_ROUNDS;

        $claim = function () use ($select, $claimable, $parameters, $claimedAt, $rounds): array {
            for ($round = 0; $round < $rounds; ++$round) {
                $ids = $this->ids($select, $parameters);

                // an idle poll stops after that one SELECT
                if ($ids === []) {
                    return [];
                }

                $token = bin2hex(random_bytes(self::TOKEN_BYTES));
                $claimed = $this->run(
                    sprintf(
                        'UPDATE %s SET claimed_at = ?, claimed_by = ? WHERE id IN (%s) AND %s',
                        $this->table,
                        $this->placeholders(\count($ids)),
                        $claimable,
                    ),
                    [$claimedAt, $token, ...$ids, ...$parameters],
                );

                if ($claimed > 0) {
                    return array_map(
                        static fn(WebhookDelivery $delivery): WebhookDelivery => $delivery->withClaimToken($token),
                        $this->deliveries(
                            sprintf('SELECT %s FROM %s WHERE claimed_by = ? %s', self::READ_COLUMNS, $this->table, self::QUEUE_ORDER),
                            [$token],
                        ),
                    );
                }
            }

            return [];
        };

        $begin = $this->dialect->writeLockBegin();

        return $begin === null || $this->pdo->inTransaction() ? $claim() : $this->underWriteLock($claim, $begin);
    }

    /**
     * One `UPDATE` that clears the lease of a pending, leased delivery — and,
     * for a claimed copy, only the lease that copy was claimed under.
     */
    #[\Override]
    public function releaseClaim(WebhookDelivery $delivery): bool
    {
        [$lease, $parameters] = $this->lease($delivery);

        return $this->run(
            sprintf(
                'UPDATE %s SET claimed_at = NULL, claimed_by = NULL WHERE id = ? AND status = ? AND claimed_at IS NOT NULL%s',
                $this->table,
                $lease,
            ),
            [$delivery->getId(), WebhookDeliveryStatus::Pending->value, ...$parameters],
        ) > 0;
    }

    #[\Override]
    public function markDelivered(WebhookDelivery $delivery): bool
    {
        return $this->finish($delivery, WebhookDeliveryStatus::Delivered);
    }

    #[\Override]
    public function markFailed(WebhookDelivery $delivery): bool
    {
        return $this->finish($delivery, WebhookDeliveryStatus::Failed);
    }

    #[\Override]
    public function getById(string $id): ?WebhookDelivery
    {
        return $this->deliveries(sprintf('SELECT %s FROM %s WHERE id = ?', self::READ_COLUMNS, $this->table), [$id])[0] ?? null;
    }

    /**
     * Deletes the deliveries in the given statuses that were created before
     * the moment, and returns how many. With no status given: the finished
     * ones, `Delivered` and `Failed`.
     */
    public function deleteOlderThan(DateTimeImmutable $threshold, WebhookDeliveryStatus ...$statuses): int
    {
        $values = [];

        foreach ($statuses === [] ? [WebhookDeliveryStatus::Delivered, WebhookDeliveryStatus::Failed] : $statuses as $status) {
            $values[] = $status->value;
        }

        return $this->run(
            sprintf('DELETE FROM %s WHERE status IN (%s) AND created_at < ?', $this->table, $this->placeholders(\count($values))),
            [...$values, $this->mapper->format($threshold)],
        );
    }

    /**
     * The outcome as one guarded `UPDATE`: the status, the attempt the copy
     * carries, and no lease — a lease over a finished delivery would only
     * keep it looking busy.
     */
    private function finish(WebhookDelivery $delivery, WebhookDeliveryStatus $status): bool
    {
        [$lease, $parameters] = $this->lease($delivery);

        // the status goes from pending to a final one, so a matched row is
        // always a changed row: the count answers on every database
        return $this->run(
            sprintf(
                'UPDATE %s SET status = ?, claimed_at = NULL, claimed_by = NULL, attempts = ?, last_attempt_at = ?, last_error = ?'
                . ' WHERE id = ? AND status = ?%s',
                $this->table,
                $lease,
            ),
            [
                $status->value,
                $delivery->getAttempts(),
                $this->moment($delivery->getLastAttemptAt()),
                $this->errorText($delivery),
                $delivery->getId(),
                WebhookDeliveryStatus::Pending->value,
                ...$parameters,
            ],
        ) > 0;
    }

    /**
     * The fence of a claimed copy: its token must still be the row's lease.
     * A copy without a token is not fenced.
     *
     * @return array{string, list<string>} SQL to append to a `WHERE`, and its parameters
     */
    private function lease(WebhookDelivery $delivery): array
    {
        $token = $delivery->getClaimToken();

        return $token === null ? ['', []] : [' AND claimed_by = ?', [$token]];
    }

    /**
     * Pending, with a free lease, and ready for another attempt.
     *
     * @param array<int, DateTimeImmutable> $readyThresholds
     *
     * @return array{string, list<int|string>} a condition and its parameters
     */
    private function claimable(array $readyThresholds, int $maxAttempts, string $leaseExpiry): array
    {
        $condition = 'status = ? AND (claimed_at IS NULL OR claimed_at <= ?)';
        $parameters = [WebhookDeliveryStatus::Pending->value, $leaseExpiry];

        if ($readyThresholds === []) {
            return [$condition, $parameters];
        }

        // the core hands the map back in ascending order; sorting here means
        // the ranges below are built from neighbours even if a caller builds
        // the map by hand and does not sort it
        ksort($readyThresholds);

        // `attempts >= ?` is not an optimisation: a delivery out of attempts
        // can only be marked failed, and the caller can only fail what this
        // method handed out
        $ready = ['last_attempt_at IS NULL', 'attempts < ?', 'attempts >= ?'];
        array_push($parameters, array_key_first($readyThresholds), $maxAttempts);

        // walking down from the highest key: the threshold of a count applies
        // up to the next count that has its own, and the highest one has no
        // upper bound
        $upperBound = null;

        foreach (array_reverse($readyThresholds, preserve_keys: true) as $count => $threshold) {
            if ($upperBound === null) {
                $ready[] = '(attempts >= ? AND last_attempt_at <= ?)';
                array_push($parameters, $count, $this->mapper->format($threshold));
            } else {
                $ready[] = '(attempts >= ? AND last_attempt_at <= ? AND attempts < ?)';
                array_push($parameters, $count, $this->mapper->format($threshold), $upperBound);
            }

            $upperBound = $count;
        }

        return [$condition . ' AND (' . implode(' OR ', $ready) . ')', $parameters];
    }

    /**
     * Runs the claim in a transaction begun with the given statement and
     * ended with one: before PHP 8.4 PDO does not see such a transaction on
     * SQLite and refuses to commit it.
     *
     * @param \Closure(): list<WebhookDelivery> $claim
     *
     * @return list<WebhookDelivery>
     */
    private function underWriteLock(\Closure $claim, string $begin): array
    {
        $this->pdo->exec($begin);

        try {
            $claimed = $claim();
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            // a refused COMMIT leaves the transaction open: every later write
            // would join it and be lost with the connection
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // the database has already ended the transaction itself; what
                // the caller has to see is why
            }

            throw $e;
        }

        return $claimed;
    }

    /**
     * @param list<int|string|null> $parameters
     *
     * @return list<WebhookDelivery>
     */
    private function deliveries(string $sql, array $parameters): array
    {
        $statement = $this->execute($sql, $parameters);
        $deliveries = [];

        /** @var mixed $row */
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (\is_array($row)) {
                $deliveries[] = $this->mapper->map(row: $row);
            }
        }

        return $deliveries;
    }

    /**
     * @param list<int|string|null> $parameters
     *
     * @return list<string>
     */
    private function ids(string $sql, array $parameters): array
    {
        $statement = $this->execute($sql, $parameters);
        $ids = [];

        /** @var mixed $id */
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Prepares and executes a statement, and lets nothing pass that the
     * database would write differently or not at all.
     *
     * @param list<int|string|null> $parameters
     *
     * @throws \InvalidArgumentException when a value has a NUL byte and the database cannot hold it
     *
     * @return \PDOStatement<mixed>
     */
    private function execute(string $sql, array $parameters): \PDOStatement
    {
        if (!$this->dialect->holdsNul()) {
            foreach ($parameters as $parameter) {
                if (\is_string($parameter) && str_contains($parameter, "\0")) {
                    throw new \InvalidArgumentException('PostgreSQL cannot hold a NUL byte in a text value');
                }
            }
        }

        $statement = $this->pdo->prepare($sql);

        // with emulated prepares pdo_pgsql answers a string that is not valid
        // UTF-8 with false, and throws nothing under ERRMODE_EXCEPTION either
        if (!$statement->execute($parameters)) {
            throw new \PDOException('The driver did not execute the statement');
        }

        return $statement;
    }

    /**
     * Executes a statement and returns the number of rows it affected.
     *
     * @param list<int|string|null> $parameters
     */
    private function run(string $sql, array $parameters): int
    {
        $statement = $this->execute($sql, $parameters);

        return $statement->rowCount();
    }

    /**
     * @param non-empty-list<string> $columns
     */
    private function assignments(array $columns): string
    {
        return implode(' = ?, ', $columns) . ' = ?';
    }

    /**
     * @param positive-int $count
     */
    private function placeholders(int $count): string
    {
        return '?' . str_repeat(', ?', $count - 1);
    }

    /**
     * The text of the last error as the column can hold it. It often quotes
     * what the receiver answered, and refusing it would refuse the outcome:
     * the attempt would never count and the webhook go out for ever.
     */
    private function errorText(WebhookDelivery $delivery): ?string
    {
        $error = $delivery->getLastError();

        return $error === null ? null : $this->dialect->storableText($error);
    }

    private function moment(?DateTimeImmutable $moment): ?string
    {
        return $moment instanceof DateTimeImmutable ? $this->mapper->format($moment) : null;
    }
}
