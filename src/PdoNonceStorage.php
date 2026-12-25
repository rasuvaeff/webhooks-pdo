<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\NonceStorage;
use Rasuvaeff\WebhooksPdo\Internal\Dialect;
use Rasuvaeff\WebhooksPdo\Internal\Dialects;
use Rasuvaeff\WebhooksPdo\Internal\TableName;

/**
 * {@see NonceStorage} over a plain `\PDO`: SQLite, MySQL, MariaDB and
 * PostgreSQL.
 *
 * A nonce is one row and its primary key is what makes {@see self::add()}
 * atomic: of two requests that add the same nonce at once, one inserts and
 * the other is told the nonce was there. Nonces are compared byte for byte.
 *
 * The storage opens no connection and no transaction, changes no attribute
 * of the connection, and requires `PDO::ERRMODE_EXCEPTION` — under any other
 * mode a failed insert would read as "the nonce was already there".
 *
 * @api
 */
final readonly class PdoNonceStorage implements NonceStorage
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private Dialect $dialect;

    private string $table;

    /**
     * @param \PDO $pdo the application's connection
     * @param ClockInterface $clock stamps a nonce with the moment it was
     *                              added, which {@see self::deleteOlderThan()}
     *                              compares against
     *
     * @throws \InvalidArgumentException when the table name is not a valid
     *                                   identifier, the driver is not supported,
     *                                   or the connection does not throw on errors
     */
    public function __construct(
        private \PDO $pdo,
        private ClockInterface $clock,
        string $table = 'webhook_nonces',
    ) {
        $this->dialect = Dialects::forConnection($pdo);
        $this->table = $this->dialect->quoteTable(new TableName($table));

        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \InvalidArgumentException('The PDO connection must use PDO::ERRMODE_EXCEPTION');
        }
    }

    #[\Override]
    public function has(string $nonce): bool
    {
        $statement = $this->pdo->prepare(sprintf('SELECT 1 FROM %s WHERE nonce = ?', $this->table));
        $statement->execute([$nonce]);

        return $statement->fetchColumn() !== false;
    }

    #[\Override]
    public function add(string $nonce): bool
    {
        $statement = $this->pdo->prepare(rtrim(sprintf(
            'INSERT INTO %s (nonce, created_at) VALUES (?, ?) %s',
            $this->table,
            $this->dialect->unlessPresentClause(),
        )));

        try {
            $statement->execute([$nonce, $this->format($this->clock->now())]);
        } catch (\PDOException $failure) {
            if ($this->dialect->isDuplicateKey($failure)) {
                return false;
            }

            throw $failure;
        }

        return $statement->rowCount() > 0;
    }

    /**
     * Deletes the nonces added before the moment and returns how many. Keep
     * the threshold older than the tolerance the verifier allows for a
     * timestamp: a nonce deleted while its request is still acceptable can
     * be replayed.
     */
    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        $statement = $this->pdo->prepare(sprintf('DELETE FROM %s WHERE created_at < ?', $this->table));
        $statement->execute([$this->format($threshold)]);

        return $statement->rowCount();
    }

    private function format(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME_FORMAT);
    }
}
