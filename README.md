# rasuvaeff/webhooks-pdo

[![Stable Version](https://poser.pugx.org/rasuvaeff/webhooks-pdo/v/stable)](https://packagist.org/packages/rasuvaeff/webhooks-pdo)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/webhooks-pdo/downloads)](https://packagist.org/packages/rasuvaeff/webhooks-pdo)
[![Build](https://github.com/rasuvaeff/webhooks-pdo/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/webhooks-pdo/actions)
[![Static analysis](https://github.com/rasuvaeff/webhooks-pdo/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/webhooks-pdo/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/webhooks-pdo/level.svg)](https://shepherd.dev/github/rasuvaeff/webhooks-pdo)
[![License](https://poser.pugx.org/rasuvaeff/webhooks-pdo/license)](https://packagist.org/packages/rasuvaeff/webhooks-pdo)

[Русская версия](README.ru.md)

Storages for [`rasuvaeff/webhooks`](https://github.com/rasuvaeff/webhooks) over
a plain `PDO` connection: the delivery queue and the nonces of the replay
guard, on SQLite, MySQL, MariaDB and PostgreSQL, with no database abstraction
layer and no framework.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can use.

## Requirements

- PHP 8.3+
- `ext-pdo` and the driver of your database: `pdo_sqlite`, `pdo_mysql` or `pdo_pgsql`
- `rasuvaeff/webhooks` ^1.0
- SQLite 3.24+, MySQL 8.0+, MariaDB 10.6+ or PostgreSQL 9.5+

## Installation

```bash
composer require rasuvaeff/webhooks-pdo
```

## Usage

```php
use Rasuvaeff\Webhooks\ReplayGuard;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', $password);

// once: creates both tables and their indexes
WebhookSchema::create($pdo);

// the sending side: a queue of deliveries
$deliveries = new PdoWebhookDeliveryStorage($pdo);
$deliveries->save($delivery);

$policy = WebhookRetryPolicy::exponential();
$claimed = $deliveries->claimReady($now, $policy->readyThresholds($now), $policy->getMaxAttempts());

// the receiving side: every nonce is accepted once
$guard = new ReplayGuard(new PdoNonceStorage($pdo, $clock));
```

| Class | Implements | Extra |
|---|---|---|
| `PdoWebhookDeliveryStorage` | `WebhookDeliveryStorage` | `deleteOlderThan(DateTimeImmutable $threshold, WebhookDeliveryStatus ...$statuses): int` |
| `PdoNonceStorage` | `NonceStorage` | `deleteOlderThan(DateTimeImmutable $threshold): int` |

Both take a connection that uses `PDO::ERRMODE_EXCEPTION` (the default since
PHP 8.0) and an optional table name, which may be `schema.table`.
`PdoNonceStorage` also takes a clock: it stamps a nonce with the moment it
was added.

### Schema

The package runs no migrations. `WebhookSchema` gives the statements, and you
run them with the tool you already use:

```php
foreach (WebhookSchema::forDriver('mysql', 'webhook_deliveries', 'webhook_nonces') as $statement) {
    echo $statement, ";\n";
}
```

| Method | Returns |
|---|---|
| `WebhookSchema::forDriver(string $driver, string $deliveryTable = 'webhook_deliveries', string $nonceTable = 'webhook_nonces')` | the statements for `sqlite`, `mysql` (MySQL and MariaDB) or `pgsql` |
| `WebhookSchema::forConnection(PDO $pdo, ...)` | the statements for the database behind the connection |
| `WebhookSchema::create(PDO $pdo, ...)` | nothing; runs the statements, fails if a table exists |

The tables have the columns and indexes of the ones `rasuvaeff/yii3-webhooks-db`
creates. Both pairs of storages read each other's rows and work on each
other's tables, so moving from one to the other needs no data migration.

One thing differs, on MySQL and MariaDB only: the delivery `id` and the
`nonce` are `varbinary` here and `varchar` there. Under the default collation
of both servers a `varchar` key ignores case and accents, so `d-A` and `d-a`
are one delivery and a nonce is refused as a replay of another one. If your
tables were created by that package, make the keys binary:

```sql
ALTER TABLE webhook_deliveries MODIFY id varbinary(32) NOT NULL;
ALTER TABLE webhook_nonces MODIFY nonce varbinary(255) NOT NULL;
```

### Claiming

`claimReady()` selects candidates, writes a lease on those that are still
claimable, and reads back what its token marks. The `UPDATE` repeats the
whole condition, so two workers never get the same delivery. When a rival
took every candidate, the selection is repeated, up to 100 times: an empty
answer means nothing was ready. Inside your own transaction it is repeated up to
five times, because under REPEATABLE READ the transaction keeps seeing the same
rows: there an empty answer may also mean that rivals were faster.

A claimed delivery stays `pending`. Its lease ends when the worker finishes
it, releases it, or the lease runs out — then another worker may claim it, and
the late worker's writes change nothing: every write of a claimed copy carries
its token in the `WHERE`.

`save()`, `markDelivered()`, `markFailed()` and `releaseClaim()` return whether
the write landed. `false` means the storage dropped it — the lease was taken
over, or the delivery is no longer pending — and is worth a warning in the
worker's log: the receiver may get that webhook twice. The answer does not
depend on the database: MySQL and MariaDB count the rows an `UPDATE` changed,
not the ones it matched, so for a `save()` that changes nothing the storage
looks the lease up instead of trusting the count.

### Transactions

The storages never end a transaction of the caller.

On MySQL, MariaDB and PostgreSQL no call opens a transaction. On SQLite,
which has one write lock for the whole database, `claimReady()` runs in a
`BEGIN IMMEDIATE` transaction unless the caller has one open, so workers wait
for each other; give the connection a busy timeout (`PDO::ATTR_TIMEOUT`).

A nonce already present is not a failed statement on PostgreSQL, so
`add()` does not abort a transaction the caller has open.

Open your transactions with `PDO::beginTransaction()`. Before PHP 8.4 PDO does
not see a transaction begun with a raw `BEGIN` statement on SQLite, and
neither do the storages.

### The PDO object inside a framework

Give the storage the `\PDO` object of the connection your code writes
through: `$connection->getNativeConnection()` in Doctrine DBAL,
`DB::connection()->getPdo()` in Laravel. A storage on another connection keeps working, but outside any transaction the application has open.

The storage keeps the object it was constructed with, and a framework replaces
that object when it reconnects — Laravel after a lost connection, Doctrine DBAL
after `close()`. A storage built before the reconnect then holds a connection
the framework no longer uses. In a short request this does not come up. In a
long-lived process — a queue worker, Octane, RoadRunner — do not keep the
storage as a singleton: build it per job or per request (`scoped()` in
Laravel's container), from the PDO object the connection holds at that moment.

### Cleaning up

Nothing is deleted on its own. Call both on a schedule:

```php
$deliveries->deleteOlderThan($now->modify('-30 days'));
$nonces->deleteOlderThan($now->modify('-1 hour'));
```

Keep the nonce threshold older than the timestamp tolerance of your verifier:
a nonce deleted while its request is still acceptable can be replayed.
Without statuses `deleteOlderThan()` of the deliveries removes the finished
ones, `Delivered` and `Failed`.

### Errors

| Exception | When |
|---|---|
| `InvalidArgumentException` | invalid table name, unsupported driver, a connection that does not throw on errors, an id, event, URL or nonce with a NUL byte on PostgreSQL |
| `Exception\InvalidDeliveryRowException` | a row of the table does not describe a delivery |
| `PDOException` | everything the database reports, and a statement the driver refused without an error |

An error text never causes one: it is made to fit the column. On PostgreSQL,
MySQL and MariaDB what is not valid UTF-8 becomes U+FFFD, on PostgreSQL a NUL
byte too, and on MySQL and MariaDB the text ends at 65,535 bytes.

## Security

- Every value goes to the database as a bound parameter. Table names are the
  only identifiers taken from configuration: they are validated against
  `/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/` and quoted.
- Table names are configuration, not user input. Do not build them from a
  request.
- Nonces are compared byte for byte on every supported database created with
  `WebhookSchema`. A nonce column that ignores case refuses genuine requests;
  it does not let a replay through.
- The delivery table holds endpoint URLs and error texts, not payloads or
  secrets. An error text may still quote a receiver's response; treat the
  table accordingly.
- The storages do not change attributes of the connection and open no
  connection of their own.

## Examples

Runnable scripts live in [`examples/`](examples/).

## Development

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make mutation
```

`composer build` covers the storages on in-memory SQLite. The Integration
suite runs on a SQLite file by default and on a live server when
`WEBHOOKS_TEST_DB` is `mysql`, `mariadb` or `pgsql`:

```bash
docker run -d --name webhooks-mysql -p 3306:3306 -e MYSQL_DATABASE=webhooks -e MYSQL_ROOT_PASSWORD=webhooks mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app -e WEBHOOKS_TEST_DB=mysql \
  <php image with pdo_mysql and pdo_pgsql> vendor/bin/testo --suite=Integration
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
