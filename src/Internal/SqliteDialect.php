<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Internal;

/**
 * @internal
 */
final readonly class SqliteDialect implements Dialect
{
    #[\Override]
    public function quote(string $identifier): string
    {
        return '"' . $identifier . '"';
    }

    #[\Override]
    public function quoteTable(TableName $table): string
    {
        return ($table->schema === null ? '' : $this->quote($table->schema) . '.') . $this->quote($table->table);
    }

    #[\Override]
    public function upsertClause(array $columns): string
    {
        $assignments = [];

        foreach ($columns as $column) {
            $assignments[] = sprintf('%1$s = excluded.%1$s', $this->quote($column));
        }

        return 'ON CONFLICT ("id") DO UPDATE SET ' . implode(', ', $assignments);
    }

    #[\Override]
    public function unlessPresentClause(): string
    {
        return 'ON CONFLICT ("nonce") DO NOTHING';
    }

    /**
     * The insert never fails on a nonce already there, so no failure is one.
     */
    #[\Override]
    public function isDuplicateKey(\PDOException $failure): bool
    {
        return false;
    }

    #[\Override]
    public function holdsNul(): bool
    {
        return true;
    }

    #[\Override]
    public function storableText(string $text): string
    {
        return $text;
    }

    /**
     * A deferred transaction that reads and then writes cannot wait for
     * another writer: SQLite fails it at once, whatever the busy timeout.
     * `IMMEDIATE` takes the write lock up front, where the timeout applies.
     */
    #[\Override]
    public function writeLockBegin(): string
    {
        return 'BEGIN IMMEDIATE';
    }

    #[\Override]
    public function deliverySchema(TableName $table): array
    {
        $name = $this->quoteTable($table);

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    "id" varchar(32) NOT NULL PRIMARY KEY,
                    "event_id" varchar(255) NOT NULL,
                    "event_type" varchar(255) NOT NULL,
                    "endpoint_url" text NOT NULL,
                    "status" varchar(32) NOT NULL,
                    "created_at" varchar(30) NOT NULL,
                    "attempts" integer NOT NULL DEFAULT 0,
                    "last_attempt_at" varchar(30),
                    "last_error" text,
                    "claimed_at" varchar(30),
                    "claimed_by" varchar(32)
                )
                SQL,
            $this->index($table, 'status_created', '"status", "created_at"'),
            $this->index($table, 'event_id', '"event_id"'),
            $this->index($table, 'claimed_by', '"claimed_by"'),
        ];
    }

    #[\Override]
    public function nonceSchema(TableName $table): array
    {
        $name = $this->quoteTable($table);

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    "nonce" varchar(255) NOT NULL PRIMARY KEY,
                    "created_at" varchar(30) NOT NULL
                )
                SQL,
            $this->index($table, 'created_at', '"created_at"'),
        ];
    }

    /**
     * SQLite names the database on the index and the bare table after `ON`:
     * `CREATE INDEX "aux"."idx" ON "t"`.
     *
     * @return non-empty-string
     */
    private function index(TableName $table, string $suffix, string $columns): string
    {
        return sprintf(
            'CREATE INDEX %s%s ON %s (%s)',
            $table->schema === null ? '' : $this->quote($table->schema) . '.',
            $this->quote(sprintf('idx_%s_%s', $table->forIndexName(), $suffix)),
            $this->quote($table->table),
            $columns,
        );
    }
}
