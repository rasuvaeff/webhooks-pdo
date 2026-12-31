<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\Tests\Support\Sim\WorkerPoolMachine;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Deterministic simulation: three workers, leases, virtual time, crashes,
 * and leases that run out while their worker is still delivering (#38).
 */
#[Test]
#[Covers(PdoWebhookDeliveryStorage::class)]
final class PdoWebhookDeliveryStorageSimulationTest
{
    #[Property(runs: 100, timeoutMs: 5000)]
    public function workersFollowingTheProtocolSettleEveryDelivery(RuleSequence $sequence): void
    {
        $machine = null;

        $sequence->run(factory: static function () use (&$machine): WorkerPoolMachine {
            return $machine = new WorkerPoolMachine();
        });

        \assert($machine instanceof WorkerPoolMachine);
        Classify::when($machine->leaseOverrun, label: 'a lease overran');
        Classify::when($machine->crashed, label: 'a worker crashed holding work');
        Classify::when($machine->received->duplicates() !== [], label: 'a webhook POSTed twice');
        $machine->drain();

        Assert::same($machine->unsettled(), []);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function workersFollowingTheProtocolSettleEveryDeliveryGenerators(): array
    {
        return ['sequence' => Gen::rules(WorkerPoolMachine::class, minLength: 0, maxLength: 120)];
    }
}
