---
name: rasuvaeff-webhooks-pdo
description: >-
  Webhook delivery queue and replay-guard nonces on plain PDO with
  rasuvaeff/webhooks-pdo — PdoWebhookDeliveryStorage, PdoNonceStorage,
  WebhookSchema, SQLite, MySQL, MariaDB, PostgreSQL. Use when wiring
  rasuvaeff/webhooks to a database without yiisoft/db, creating the
  webhook_deliveries and webhook_nonces tables, writing a delivery worker, or
  debugging duplicate deliveries, stuck deliveries or rejected webhooks in a
  project that has this package installed.
---

# rasuvaeff/webhooks-pdo

`PdoWebhookDeliveryStorage` and `PdoNonceStorage` are the storages of
`rasuvaeff/webhooks` over a plain `\PDO` connection. Namespace
`Rasuvaeff\WebhooksPdo\`.

## Safety rules — verify these on every change

1. **Workers claim; they never poll `findPending()`.** `findPending()` is a
   plain read: every worker gets the same batch and the receiver gets each
   webhook once per worker. Use `claimReady()`.

2. **Every claimed delivery is moved on.** `markDelivered()`,
   `markFailed()`, or `save()` followed by `releaseClaim()`. A delivery left
   alone waits out the whole lease.

3. **`leaseSeconds` outlives the slowest attempt.** A lease that runs out
   under a worker still sending lets a second worker send the same webhook.

4. **Keep the claim token.** Pass the copy `claimReady()` returned (or one
   derived from it with `withAttempt()`) to every later call. A copy read
   with `getById()` is not fenced and overwrites whatever another worker did.

5. **The connection must throw on errors.** `PDO::ERRMODE_EXCEPTION`. The
   constructors refuse any other mode; do not catch that and continue.

6. **Take the schema from `WebhookSchema`.** On MySQL and MariaDB the key
   columns must be `varbinary`; a `varchar` key ignores case and accents.

7. **Delete old nonces later than the verifier's timestamp tolerance.** A
   nonce deleted while its request is still acceptable can be replayed.

## Wiring

```php
use Rasuvaeff\Webhooks\ReplayGuard;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

WebhookSchema::create($pdo); // once; or paste WebhookSchema::forDriver('mysql') into a migration

$deliveries = new PdoWebhookDeliveryStorage($pdo);
$guard = new ReplayGuard(new PdoNonceStorage($pdo, $clock));
```

Worker loop:

```php
$policy = WebhookRetryPolicy::exponential();

foreach ($deliveries->claimReady($now, $policy->readyThresholds($now), $policy->getMaxAttempts()) as $delivery) {
    $error = $send($delivery);                    // null on success
    $attempted = $delivery->withAttempt($now, $error);

    if ($error === null) {
        $deliveries->markDelivered($attempted);
    } elseif ($policy->shouldRetry($attempted)) {
        $deliveries->save($attempted);
        $deliveries->releaseClaim($attempted);
    } else {
        $deliveries->markFailed($attempted);
    }
}
```

## Debugging

| Symptom | Likely cause |
|---|---|
| The receiver gets a webhook twice | workers read `findPending()`; or `leaseSeconds` shorter than an attempt |
| A delivery is not retried for minutes | it was not released after a failed attempt and waits out its lease |
| A delivery stays `pending` forever | `maxAttempts` passed to `claimReady()` differs from the policy's; or nobody runs a worker |
| An outcome is not recorded | the worker passed a copy whose lease another worker took over |
| Genuine webhooks rejected as replays on MySQL | the `nonce` column is `varchar`; make it `varbinary(255)` |
| `database is locked` on SQLite | no busy timeout on the connection |
| The tables grow without bound | nobody calls `deleteOlderThan()` |
