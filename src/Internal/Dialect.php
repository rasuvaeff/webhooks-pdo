<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Internal;

/**
 * Where the supported databases disagree: quoting, the upsert, how an insert
 * finds its key taken, locking for a claim, and the DDL.
 *
 * @internal
 */
interface Dialect
{
    public function quote(string $identifier): string;

    public function quoteTable(TableName $table): string;

    /**
     * What follows `INSERT ... VALUES (...)` of a delivery to make it update
     * the given columns of the row with the same id instead.
     *
     * @param non-empty-list<string> $columns
     */
    public function upsertClause(array $columns): string;

    /**
     * What follows `INSERT ... VALUES (...)` of a nonce so that one already
     * present makes the statement write nothing instead of failing; an empty
     * string where the database has to fail and {@see self::isDuplicateKey()}
     * reads the failure.
     *
     * Not failing matters on PostgreSQL: there a failed statement aborts the
     * transaction the caller may have open.
     */
    public function unlessPresentClause(): string;

    /**
     * Whether the failure says "the key is already there" and nothing else.
     */
    public function isDuplicateKey(\PDOException $failure): bool;

    /**
     * Whether a text value keeps a NUL byte. libpq takes a parameter as a
     * C string, so PostgreSQL would store what comes before the byte and
     * report success.
     */
    public function holdsNul(): bool;

    /**
     * A free text made to fit the `last_error` column: what the database
     * would refuse is replaced or cut off.
     */
    public function storableText(string $text): string;

    /**
     * The statement that opens a transaction holding the write lock from its
     * first moment, for a database that locks as a whole; null where rows are
     * locked one by one and a claim needs no transaction.
     */
    public function writeLockBegin(): ?string;

    /**
     * @return non-empty-list<non-empty-string> the statements that create the table of deliveries and its indexes
     */
    public function deliverySchema(TableName $table): array;

    /**
     * @return non-empty-list<non-empty-string> the statements that create the table of nonces and its index
     */
    public function nonceSchema(TableName $table): array;
}
