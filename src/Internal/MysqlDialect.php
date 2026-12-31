<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Internal;

/**
 * MySQL and MariaDB: PDO reports both as `mysql`.
 *
 * The two key columns are `varbinary`. A `varchar` key compares by the
 * collation of the table, and the defaults of both servers ignore case and
 * accents (MariaDB also trailing spaces): two deliveries whose ids differ
 * only in case would be one row, and a nonce would be refused as a replay
 * of another one. No binary collation carries the same name on both servers,
 * so the column is bytes.
 *
 * @internal
 */
final readonly class MysqlDialect implements Dialect
{
    private const int DUPLICATE_ENTRY = 1062;

    /** What a `text` column holds. */
    private const int TEXT_BYTES = 65_535;

    #[\Override]
    public function quote(string $identifier): string
    {
        return '`' . $identifier . '`';
    }

    #[\Override]
    public function quoteTable(TableName $table): string
    {
        return ($table->schema === null ? '' : $this->quote($table->schema) . '.') . $this->quote($table->table);
    }

    /**
     * `VALUES(col)` rather than a row alias: MariaDB has no alias form, and
     * MySQL still accepts this one.
     */
    #[\Override]
    public function upsertClause(array $columns): string
    {
        $assignments = [];

        foreach ($columns as $column) {
            $assignments[] = sprintf('%1$s = VALUES(%1$s)', $this->quote($column));
        }

        return 'ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }

    /**
     * Neither form MySQL offers is safe. `INSERT IGNORE` also turns a value
     * too long for its column into a silent truncation. `ON DUPLICATE KEY
     * UPDATE` reports one affected row for an untouched duplicate on a
     * connection opened with `PDO::MYSQL_ATTR_FOUND_ROWS`, which would read
     * as a nonce accepted. A plain insert fails with error 1062, and unlike
     * PostgreSQL a failed statement leaves the transaction usable.
     */
    #[\Override]
    public function unlessPresentClause(): string
    {
        return '';
    }

    #[\Override]
    public function isDuplicateKey(\PDOException $failure): bool
    {
        return ($failure->errorInfo[1] ?? null) === self::DUPLICATE_ENTRY;
    }

    #[\Override]
    public function holdsNul(): bool
    {
        return true;
    }

    #[\Override]
    public function storableText(string $text): string
    {
        return Utf8::cut(Utf8::valid($text), self::TEXT_BYTES);
    }

    #[\Override]
    public function writeLockBegin(): ?string
    {
        return null;
    }

    #[\Override]
    public function deliverySchema(TableName $table): array
    {
        $name = $this->quoteTable($table);

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    `id` varbinary(32) NOT NULL PRIMARY KEY,
                    `event_id` varchar(255) NOT NULL,
                    `event_type` varchar(255) NOT NULL,
                    `endpoint_url` text NOT NULL,
                    `status` varchar(32) NOT NULL,
                    `created_at` varchar(30) NOT NULL,
                    `attempts` integer NOT NULL DEFAULT 0,
                    `last_attempt_at` varchar(30),
                    `last_error` text,
                    `claimed_at` varchar(30),
                    `claimed_by` varchar(32)
                )
                SQL,
            $this->index($table, 'status_created', '`status`, `created_at`'),
            $this->index($table, 'event_id', '`event_id`'),
            $this->index($table, 'claimed_by', '`claimed_by`'),
        ];
    }

    #[\Override]
    public function nonceSchema(TableName $table): array
    {
        $name = $this->quoteTable($table);

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    `nonce` varbinary(255) NOT NULL PRIMARY KEY,
                    `created_at` varchar(30) NOT NULL
                )
                SQL,
            $this->index($table, 'created_at', '`created_at`'),
        ];
    }

    /**
     * @return non-empty-string
     */
    private function index(TableName $table, string $suffix, string $columns): string
    {
        return sprintf(
            'CREATE INDEX %s ON %s (%s)',
            $this->quote(sprintf('idx_%s_%s', $table->forIndexName(), $suffix)),
            $this->quoteTable($table),
            $columns,
        );
    }
}
