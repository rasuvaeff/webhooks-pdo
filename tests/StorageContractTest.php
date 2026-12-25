<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests;

use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\Tests\Support\FixedClock;
use Rasuvaeff\WebhooksPdo\WebhookSchema;
use Rasuvaeff\WebhooksTesting\DeliveryStorageScenario;
use Rasuvaeff\WebhooksTesting\NonceStorageScenario;
use Rasuvaeff\WebhooksTesting\StorageContract;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The contracts of `rasuvaeff/webhooks` storages, as
 * `rasuvaeff/webhooks-testing` states them, on SQLite.
 */
#[Test]
#[Covers(PdoWebhookDeliveryStorage::class)]
#[Covers(PdoNonceStorage::class)]
final class StorageContractTest
{
    #[ExpectNoAssertions]
    #[DataProvider('deliveryProvider')]
    public function theDeliveryStorageMeetsTheContract(DeliveryStorageScenario $scenario): void
    {
        $scenario->run(static fn(): PdoWebhookDeliveryStorage => new PdoWebhookDeliveryStorage(self::database()));
    }

    #[ExpectNoAssertions]
    #[DataProvider('nonceProvider')]
    public function theNonceStorageMeetsTheContract(NonceStorageScenario $scenario): void
    {
        $scenario->run(static fn(): PdoNonceStorage => new PdoNonceStorage(self::database(), new FixedClock()));
    }

    /**
     * @return iterable<string, array{DeliveryStorageScenario}>
     */
    public static function deliveryProvider(): iterable
    {
        foreach (StorageContract::deliveryScenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    /**
     * @return iterable<string, array{NonceStorageScenario}>
     */
    public static function nonceProvider(): iterable
    {
        foreach (StorageContract::nonceScenarios() as $name => $scenario) {
            yield $name => [$scenario];
        }
    }

    private static function database(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        WebhookSchema::create($pdo);

        return $pdo;
    }
}
