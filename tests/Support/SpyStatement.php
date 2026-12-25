<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Support;

/**
 * The statement of {@see SpyPdo}: when the connection plays MySQL, SQLite's
 * "UNIQUE constraint failed" becomes MySQL's error 1062.
 */
final class SpyStatement extends \PDOStatement
{
    /** Whether the last UPDATE left every delivery row as it was. */
    private bool $changedNothing = false;

    private function __construct(
        private readonly bool $asMysql,
        private readonly \PDO $pdo,
    ) {}

    /**
     * MySQL counts the rows an UPDATE changed, SQLite the rows it matched. With
     * the `mysql` name an UPDATE that leaves the deliveries as they were
     * reports no row, as it would there.
     */
    #[\Override]
    public function rowCount(): int
    {
        return $this->asMysql && $this->changedNothing ? 0 : parent::rowCount();
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        if ($this->asMysql && str_starts_with($this->queryString, 'UPDATE')) {
            $before = $this->deliveries();
            $done = parent::execute($params);
            $this->changedNothing = $before === $this->deliveries();

            return $done;
        }

        try {
            return parent::execute($params);
        } catch (\PDOException $failure) {
            if ($this->asMysql && str_contains($failure->getMessage(), 'UNIQUE constraint failed')) {
                $failure->errorInfo = ['23000', 1062, 'Duplicate entry for key PRIMARY'];
            }

            throw $failure;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deliveries(): array
    {
        try {
            /** @var list<array<string, mixed>> */
            return $this->pdo->query('SELECT * FROM webhook_deliveries ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            // a test on another table: nothing to compare
            return [];
        }
    }
}
