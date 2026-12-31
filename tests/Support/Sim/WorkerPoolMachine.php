<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Support\Sim;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Sim\Drain;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\LeaseLedger;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

/**
 * Deterministic simulation of three workers following the README protocol
 * against one {@see PdoWebhookDeliveryStorage}: claim a batch, keep it in flight
 * across other steps, then deliver, fail or crash. Time is virtual and runs
 * past a lease while a worker still holds the delivery: the README allows the
 * duplicate POST an overrun causes, and nothing else (#38) — no claim inside
 * another worker's live lease, no attempt count going backwards.
 */
final class WorkerPoolMachine
{
    public const int LEASE_SECONDS = 300;

    public const int MAX_ATTEMPTS = 3;

    public const int WORKERS = 3;

    public readonly PdoWebhookDeliveryStorage $storage;

    public readonly SimClock $clock;

    public readonly LeaseLedger $leases;

    public readonly EffectLedger $received;

    public readonly Trace $trace;

    private readonly \PDO $pdo;

    private readonly WebhookRetryPolicy $policy;

    private readonly WebhookEndpoint $endpoint;

    /** @var array<int, list<WebhookDelivery>> worker => its copies, in claim order (parallel to the ledger) */
    private array $copies = [];

    /** @var array<string, true> */
    public array $terminallyRejected = [];

    /** @var array<string, array{status: WebhookDeliveryStatus, attempts: int}> */
    private array $seen = [];

    /** @var list<string> */
    public array $ids = [];

    public bool $leaseOverrun = false;

    public bool $crashed = false;

    public function __construct()
    {
        $this->pdo = new \PDO('sqlite::memory:');
        WebhookSchema::create($this->pdo);
        $this->storage = new PdoWebhookDeliveryStorage($this->pdo);
        $this->clock = new SimClock();
        $this->leases = new LeaseLedger();
        $this->received = new EffectLedger();
        $this->trace = new Trace();
        $this->policy = WebhookRetryPolicy::fixed(maxAttempts: self::MAX_ATTEMPTS, delaySeconds: 60);
        $this->endpoint = new WebhookEndpoint(url: 'https://receiver.example.com/hook', secret: 'whsec_sim');
    }

    #[Rule]
    public function enqueue(): void
    {
        $id = 'd' . \count($this->ids);
        $this->storage->save(WebhookDelivery::create(
            event: WebhookEvent::create(type: 'evt', payload: '{}'),
            endpoint: $this->endpoint,
            createdAt: $this->clock->now(),
            id: $id,
        ));
        $this->ids[] = $id;
        $this->trace->add('enqueue ' . $id);
    }

    #[Rule]
    public function claim(int $worker): void
    {
        $now = $this->clock->now();
        $batch = $this->storage->claimReady(
            now: $now,
            readyThresholds: $this->policy->readyThresholds($now),
            maxAttempts: self::MAX_ATTEMPTS,
            leaseSeconds: self::LEASE_SECONDS,
            limit: 2,
        );
        $this->trace->add(\sprintf('w%d claims [%s]', $worker, implode(',', array_map(static fn(WebhookDelivery $d): string => $d->getId(), $batch))));

        foreach ($batch as $delivery) {
            $id = $delivery->getId();

            if ($this->heldPastItsLease($id)) {
                $this->leaseOverrun = true;
            }

            $preempted = $this->leases->grant($id, 'w' . $worker, now: $this->clock->seconds(), ttl: self::LEASE_SECONDS);

            if ($preempted instanceof \Rasuvaeff\PropertyTesting\Sim\Lease) {
                throw new SimulationViolation(\sprintf(
                    'w%d claimed %s while %s holds it inside its lease (%ds left)',
                    $worker,
                    $id,
                    $preempted->holder,
                    $preempted->expiresAt - $this->clock->seconds(),
                ), $this->trace);
            }

            $this->copies[$worker][] = $delivery;
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function claimGenerators(): array
    {
        return ['worker' => Gen::intBetween(0, self::WORKERS - 1)];
    }

    #[Rule]
    public function deliver(int $worker): void
    {
        $this->finish($worker, 'ok');
    }

    /** @return array<string, ArbitraryInterface> */
    public static function deliverGenerators(): array
    {
        return self::claimGenerators();
    }

    #[Rule]
    public function failRetryably(int $worker): void
    {
        $this->finish($worker, 'retryable');
    }

    /** @return array<string, ArbitraryInterface> */
    public static function failRetryablyGenerators(): array
    {
        return self::claimGenerators();
    }

    #[Rule]
    public function failTerminally(int $worker): void
    {
        $this->finish($worker, 'terminal');
    }

    /** @return array<string, ArbitraryInterface> */
    public static function failTerminallyGenerators(): array
    {
        return self::claimGenerators();
    }

    #[Rule]
    public function crash(int $worker): void
    {
        if ($this->leases->forget('w' . $worker) !== []) {
            $this->crashed = true;
        }

        $this->copies[$worker] = [];
        $this->trace->add('w' . $worker . ' crashes');
    }

    /** @return array<string, ArbitraryInterface> */
    public static function crashGenerators(): array
    {
        return self::claimGenerators();
    }

    #[Rule]
    public function advance(int $seconds): void
    {
        $this->clock->advance($seconds);
        $this->trace->add('+' . $seconds . 's');
    }

    /** @return array<string, ArbitraryInterface> */
    public static function advanceGenerators(): array
    {
        return ['seconds' => Gen::intBetween(1, 2 * self::LEASE_SECONDS)];
    }

    #[Invariant]
    public function terminalStatusNeverChangesAndAttemptsNeverDecrease(): void
    {
        foreach ($this->rows() as $id => $delivery) {
            $before = $this->seen[$id] ?? null;
            $status = $delivery->getStatus();

            if ($before !== null) {
                if ($before['status'] !== WebhookDeliveryStatus::Pending && $status !== $before['status']) {
                    throw new SimulationViolation(\sprintf('%s went %s -> %s', $id, $before['status']->value, $status->value), $this->trace);
                }

                if ($delivery->getAttempts() < $before['attempts']) {
                    throw new SimulationViolation(\sprintf(
                        '%s attempts went %d -> %d (lease overrun: %s)',
                        $id,
                        $before['attempts'],
                        $delivery->getAttempts(),
                        $this->leaseOverrun ? 'yes' : 'no',
                    ), $this->trace);
                }
            }

            $this->seen[$id] = ['status' => $status, 'attempts' => $delivery->getAttempts()];
        }
    }

    #[Invariant]
    public function deliveredOnlyAfterTheReceiverGotIt(): void
    {
        foreach ($this->rows() as $id => $delivery) {
            if ($delivery->getStatus() === WebhookDeliveryStatus::Delivered && $this->received->count($id) === 0) {
                throw new SimulationViolation($id . ' is Delivered but the receiver never got it', $this->trace);
            }
        }
    }

    #[Invariant]
    public function failedOnlyWhenExhaustedOrRejected(): void
    {
        foreach ($this->rows() as $id => $delivery) {
            if ($delivery->getStatus() === WebhookDeliveryStatus::Failed
                && $delivery->getAttempts() < self::MAX_ATTEMPTS
                && !isset($this->terminallyRejected[$id])) {
                throw new SimulationViolation(\sprintf('%s is Failed with %d attempts and no terminal rejection', $id, $delivery->getAttempts()), $this->trace);
            }
        }
    }

    #[Invariant]
    public function receivedOnceUnlessALeaseOverranOrAWorkerCrashed(): void
    {
        if ($this->leaseOverrun || $this->crashed || $this->received->duplicates() === []) {
            return;
        }

        throw new SimulationViolation('POSTed more than once: ' . implode(', ', $this->received->duplicates()), $this->trace);
    }

    /**
     * In-flight work is abandoned, time passes every lease and backoff, and
     * one worker keeps going until nothing is pending.
     */
    public function drain(): void
    {
        for ($worker = 0; $worker < self::WORKERS; ++$worker) {
            $this->leases->forget('w' . $worker);
            $this->copies[$worker] = [];
        }

        (new Drain(maxRounds: 10 * self::MAX_ATTEMPTS + \count($this->ids)))->run(
            fn(): bool => $this->unsettled() === [],
            function (): void {
                $this->clock->advance(self::LEASE_SECONDS + 1);
                $this->claim(0);

                while (($this->copies[0] ?? []) !== []) {
                    $this->deliver(0);
                }
            },
            $this->trace,
        );
    }

    /** @return list<string> */
    public function unsettled(): array
    {
        $ids = [];

        foreach ($this->rows() as $id => $delivery) {
            if ($delivery->getStatus() === WebhookDeliveryStatus::Pending) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return array<string, WebhookDelivery> every row of the table, read back through the storage */
    private function rows(): array
    {
        $statement = $this->pdo->query('SELECT id FROM webhook_deliveries ORDER BY id');
        \assert($statement instanceof \PDOStatement);
        $deliveries = [];

        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            \assert(\is_string($id));
            $delivery = $this->storage->getById($id);
            \assert($delivery instanceof WebhookDelivery);
            $deliveries[$id] = $delivery;
        }

        return $deliveries;
    }

    /**
     * Whether some worker still holds $id although its lease has run out.
     */
    private function heldPastItsLease(string $id): bool
    {
        for ($worker = 0; $worker < self::WORKERS; ++$worker) {
            foreach ($this->leases->heldBy('w' . $worker) as $lease) {
                if ($lease->key === $id && !$lease->isValidAt($this->clock->seconds())) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The README protocol for the oldest delivery the worker holds.
     */
    private function finish(int $worker, string $outcome): void
    {
        $lease = $this->leases->take('w' . $worker);

        if (!$lease instanceof \Rasuvaeff\PropertyTesting\Sim\Lease) {
            return;
        }

        $copy = array_shift($this->copies[$worker]);
        \assert($copy instanceof WebhookDelivery);
        $id = $copy->getId();

        if (!$lease->isValidAt($this->clock->seconds())) {
            $this->leaseOverrun = true;
        }

        if ($copy->getAttempts() >= self::MAX_ATTEMPTS) {
            $this->storage->markFailed($copy);
            $this->trace->add(\sprintf('w%d fails exhausted %s', $worker, $id));

            return;
        }

        $attempted = $copy->withAttempt(at: $this->clock->now(), error: $outcome === 'ok' ? null : 'HTTP 503');

        if ($outcome === 'ok') {
            $this->received->record($id);
            $this->storage->markDelivered($attempted);
        } elseif ($outcome === 'terminal') {
            $this->terminallyRejected[$id] = true;
            $this->storage->markFailed($attempted);
        } elseif (!$this->policy->shouldRetry($attempted)) {
            $this->storage->markFailed($attempted);
        } else {
            $this->storage->save($attempted);
            $this->storage->releaseClaim($attempted);
        }

        $this->trace->add(\sprintf('w%d %s %s (attempt %d)', $worker, $outcome, $id, $attempted->getAttempts()));
    }
}
