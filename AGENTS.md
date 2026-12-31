# AGENTS.md — webhooks-pdo

Guidance for AI agents working on this package. Read before changing code.

## What this is

Storages for `rasuvaeff/webhooks` over a plain `\PDO` connection: SQLite,
MySQL, MariaDB and PostgreSQL. No framework and no database abstraction layer.
Namespace: `Rasuvaeff\WebhooksPdo`.

Public API:
- `PdoWebhookDeliveryStorage implements WebhookDeliveryStorage` — plus
  `deleteOlderThan()`.
- `PdoNonceStorage implements NonceStorage` — plus `deleteOlderThan()`.
- `WebhookSchema` — the DDL of both tables as statements: `forDriver()`,
  `forConnection()`, `create()`.
- `Exception\InvalidDeliveryRowException`.

Internal (`Internal\`, `@internal`): `Dialect` and its three implementations
(`SqliteDialect`, `MysqlDialect`, `PgsqlDialect`), `Dialects` (driver name →
dialect), `DeliveryRowMapper`, `TableName`.

The core contracts live in `rasuvaeff/webhooks`; the scenarios the storages
must pass live in `rasuvaeff/webhooks-testing`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **A claim writes a lease and nothing else.** `claimReady()` sets
   `claimed_at` and `claimed_by`; the status stays `pending`. `markDelivered()`
   and `markFailed()` are the only writers of the status, under
   `status = 'pending'`; `save()` never touches the status of a row that
   exists. A claim that flipped the status would put every claimed delivery
   outside that condition and every outcome would be dropped.
4. **A claimed copy is fenced by its token; a copy without one is not.**
   `save()`, `markDelivered()`, `markFailed()` and `releaseClaim()` add
   `claimed_by = ?` for a copy that carries a token, and the delivery id is in
   every `WHERE`. `tests/StorageContractTest.php` fails when this breaks.
   All four answer whether the write landed. `markDelivered()` and
   `markFailed()` take it from the row count — the status always changes, so a
   matched row is a changed row. `save()` cannot: MySQL and MariaDB count
   changed rows, and the same copy saved twice changes nothing. When the count
   is zero it looks the lease up (`holdsLease()`); do not drop that query, the
   `mysql` and `mariadb` legs of `database-integration` fail without it and
   SQLite and PostgreSQL do not.
5. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer test:integration
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **Keys are bytes on MySQL and MariaDB**: `id varbinary(32)`,
  `nonce varbinary(255)`. A `varchar` key compares by the table's collation,
  and the defaults of both servers ignore case and accents (MariaDB also
  trailing spaces): two deliveries would be one row, and a nonce would be
  refused as a replay of another. No binary collation has the same name on
  both servers, hence the type. Do not "align" the type with
  `rasuvaeff/yii3-webhooks-db`; the three byte-level scenarios of
  `webhooks-testing` fail on its `varchar` keys.
- **The tables work for `rasuvaeff/yii3-webhooks-db` and the other way
  round**, apart from those two key types. A schema change is a change for
  both packages: run each pair of storages against the other's tables on
  MySQL, MariaDB and PostgreSQL before releasing.
- **Database differences live in `Internal\*Dialect`, not in the storages.**
  A new difference is a new `Dialect` method with three implementations and a
  line in `DialectsTest`.
- **The claiming `UPDATE` repeats the whole claimable condition.** The
  candidate list is a snapshot; the lease and the status are re-checked where
  the row is locked, so a worker that lost the race stamps nothing.
- **The claim repeats its selection** (`CLAIM_ROUNDS`) when a rival took
  every candidate. An empty answer must mean "nothing is ready": a worker
  that loops until empty would otherwise stop on a non-empty queue. Inside the
  caller's transaction the limit is `CLAIM_ROUNDS_IN_A_TRANSACTION`: under
  REPEATABLE READ the snapshot never changes, so do not make the loop endless.
- **Every statement goes through `execute()`.** It throws when the driver
  answers `false` (pdo_pgsql with emulated prepares does so without an error)
  and refuses a NUL byte where the database would cut the value
  (`Dialect::holdsNul()`).
- **`last_error` is repaired, never refused** (`Dialect::storableText()`). A
  refused outcome does not count the attempt, and the webhook goes out for ever.
- **Cleanup never replaces the failure**, and `COMMIT` is inside the `try`:
  SQLite leaves the transaction open when it refuses one.
- **On server databases a claim opens no transaction**: three statements,
  each atomic. On SQLite it runs in `BEGIN IMMEDIATE` unless the caller has a
  transaction: a deferred transaction that reads and then writes fails at
  once when another writer is active, and without any transaction every
  worker selects the same head of the queue.
- **A transaction begun by a statement is ended by a statement.** Before PHP
  8.4 `PDO::inTransaction()` and `PDO::commit()` do not see a `BEGIN
  IMMEDIATE` sent with `exec()` on SQLite. The local image is PHP 8.5; run the
  Unit suite in `php:8.3-cli` after touching `underWriteLock()`.
- **`claimReady()` must keep taking exhausted deliveries.** `attempts >= ?`
  in the ready condition is not an optimisation: a delivery out of attempts
  can only be marked failed, and the caller can only fail what the claim
  handed out.
- **The ready condition is built from the highest threshold down**, each
  count bounded by the next one that has its own, the highest unbounded. The
  map is sorted first; the delays themselves come from the core
  (`WebhookRetryPolicy::readyThresholds()`) and are never derived here.
- **A refused nonce must not be a failed statement on PostgreSQL** — it would
  abort the caller's transaction. Hence `ON CONFLICT ("nonce") DO NOTHING`
  there and on SQLite. On MySQL it is error 1062 from a plain `INSERT`: not
  `INSERT IGNORE` (silent truncation) and not `ON DUPLICATE KEY UPDATE` (with
  `PDO::MYSQL_ATTR_FOUND_ROWS` an untouched duplicate reports one row).
- **`releaseClaim()` rests on the row count of an `UPDATE`.** MySQL counts
  changed rows; the update turns a non-null `claimed_at` into null, so a
  matched row always counts.
- **Order is `created_at ASC, id ASC` wherever a list leaves the storage**,
  including the read-back by token.
- Datetimes are stored as `Y-m-d H:i:s` strings in UTC; `DeliveryRowMapper`
  rejects anything else with `InvalidDeliveryRowException`.
- Identifier patterns are anchored with `\z`, not `$`.
- **The Unit suite covers the storages on in-memory SQLite.**
  `tests/Support/SpyPdo` can name another driver: the storage then takes that
  driver's paths while SQLite executes the statements, and under the `mysql`
  name a violated primary key is reported as error 1062.
- **The Integration suite is where the SQL meets real servers.** Without
  `WEBHOOKS_TEST_DB` it runs on a SQLite file; with `mysql`, `mariadb` or
  `pgsql` on a live server (`WEBHOOKS_TEST_MYSQL_PORT`,
  `WEBHOOKS_TEST_MARIADB_PORT`, `WEBHOOKS_TEST_PGSQL_PORT`; database
  `webhooks`, password `webhooks`). The plain `composer:2` image has neither
  `pdo_mysql` nor `pdo_pgsql`. The two race tests start four PHP processes
  (`tests/Support/worker.php`).
- A scenario count change in `rasuvaeff/webhooks-testing` changes the number
  of datasets in both suites.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit;
  and `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build` and `composer test:integration`; if the change
  touches SQL, run the Integration suite on MySQL, MariaDB and PostgreSQL too.
  If it affects public API or release safety, also run `make release-check`.
  Paste the output.
