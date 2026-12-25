<?php

declare(strict_types=1);

/**
 * Deliveries queued in a database and worked through by a claim–attempt–
 * outcome loop, with one receiver that fails at first; then a replay guard
 * over the nonce table.
 *
 * The HTTP call is a stub here; in an application it is a WebhookDispatcher
 * of rasuvaeff/webhooks.
 *
 * Runs on an in-memory SQLite database; nothing to set up.
 */

use Psr\Clock\ClockInterface;
use Rasuvaeff\Webhooks\ReplayGuard;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:');

// both tables: run the statements here, or paste them into a migration
WebhookSchema::create($pdo);

$deliveries = new PdoWebhookDeliveryStorage($pdo);
$policy = WebhookRetryPolicy::exponential();
$now = new DateTimeImmutable('2026-01-01 12:00:00', new DateTimeZone('UTC'));

// 1. the application queues one delivery per endpoint
$event = WebhookEvent::create(type: 'order.paid', payload: '{"id":42}', occurredAt: $now, id: 'evt-42');

foreach (['https://shop.example/hook' => 'd-shop', 'https://flaky.example/hook' => 'd-flaky'] as $url => $id) {
    $deliveries->save(WebhookDelivery::create($event, new WebhookEndpoint($url, 'secret'), $now, $id));
}

// the stub of the HTTP call: the flaky receiver fails on its first attempt
$send = static fn(WebhookDelivery $delivery): ?string => str_contains($delivery->getEndpointUrl(), 'flaky') && $delivery->getAttempts() === 0
    ? 'HTTP 503'
    : null;

// 2. a worker: claim, attempt, record the outcome
$work = static function (DateTimeImmutable $now) use ($deliveries, $policy, $send): void {
    $claimed = $deliveries->claimReady($now, $policy->readyThresholds($now), $policy->getMaxAttempts());

    echo $now->format('H:i:s'), ' claimed: ', implode(', ', array_map(static fn(WebhookDelivery $d): string => $d->getId(), $claimed)) ?: 'nothing', "\n";

    foreach ($claimed as $delivery) {
        $error = $send($delivery);
        $attempted = $delivery->withAttempt($now, $error);

        if ($error === null) {
            $deliveries->markDelivered($attempted);
            echo "  {$delivery->getId()}: delivered\n";
        } elseif ($policy->shouldRetry($attempted)) {
            // keep the attempt, give the lease back: the backoff decides when it is claimed again
            $deliveries->save($attempted);
            $deliveries->releaseClaim($attempted);
            echo "  {$delivery->getId()}: {$error}, will retry\n";
        } else {
            $deliveries->markFailed($attempted);
            echo "  {$delivery->getId()}: {$error}, gave up\n";
        }
    }
};

$work($now);
$work($now->modify('+1 second'));
$work($now->modify('+1 hour'));

foreach (['d-shop', 'd-flaky'] as $id) {
    $delivery = $deliveries->getById($id);
    echo "{$id}: {$delivery?->getStatus()->value}, attempts {$delivery?->getAttempts()}\n";
}

// 3. the receiving side: a signed request is accepted once
$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01 12:00:00', new DateTimeZone('UTC'));
    }
};
$guard = new ReplayGuard(new PdoNonceStorage($pdo, $clock));

$guard->accept('evt-42:1767268800');
echo 'replayed: ', var_export($guard->isReplayed('evt-42:1767268800'), true), "\n";

try {
    $guard->accept('evt-42:1767268800');
} catch (RuntimeException $e) {
    echo 'second accept: ', $e->getMessage(), "\n";
}
