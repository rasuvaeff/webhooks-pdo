<?php

declare(strict_types=1);

/**
 * One contender of the parallel tests.
 *
 * `claim`: claims deliveries until none is left, marks each delivered and
 * prints the ids it took. `nonce`: adds every nonce of the shared list and
 * prints the ones it was the first to add.
 *
 * Arguments: mode, DSN, user, password, how many (batch size or nonces),
 * start time (a Unix timestamp every contender waits for).
 */

use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\Tests\Support\FixedClock;
use Rasuvaeff\WebhooksPdo\Tests\Support\TestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $mode, $dsn, $user, $password, $count, $startAt] = $argv;

$pdo = TestDatabase::open($dsn, $user === '' ? null : $user, $password === '' ? null : $password);

time_sleep_until((float) $startAt);

if ($mode === 'nonce') {
    $storage = new PdoNonceStorage($pdo, new FixedClock());

    for ($i = 0; $i < (int) $count; ++$i) {
        if ($storage->add(sprintf('nonce-%04d', $i))) {
            echo sprintf('nonce-%04d', $i), "\n";
        }
    }

    return;
}

$storage = new PdoWebhookDeliveryStorage($pdo);
$now = new DateTimeImmutable('2026-01-01 01:00:00', new DateTimeZone('UTC'));

while (($deliveries = $storage->claimReady($now, [], 5, 300, (int) $count)) !== []) {
    foreach ($deliveries as $delivery) {
        echo $delivery->getId(), "\n";
        $storage->markDelivered($delivery->withAttempt($now));
    }
}
