<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Internal;

use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\WebhooksPdo\Exception\InvalidDeliveryRowException;
use Rasuvaeff\WebhooksPdo\Internal\DeliveryRowMapper;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(DeliveryRowMapper::class)]
#[Covers(InvalidDeliveryRowException::class)]
final class DeliveryRowMapperTest
{
    private const array ROW = [
        'id' => 'd-1',
        'event_id' => 'evt-1',
        'event_type' => 'order.created',
        'endpoint_url' => 'https://example.com/hook',
        'status' => 'failed',
        'created_at' => '2026-01-01 00:00:05',
        'attempts' => 3,
        'last_attempt_at' => '2026-01-01 00:10:00',
        'last_error' => 'HTTP 500',
    ];

    public function mapsARow(): void
    {
        $delivery = (new DeliveryRowMapper())->map(self::ROW);

        Assert::same(
            [$delivery->getId(), $delivery->getEventId(), $delivery->getEventType(), $delivery->getEndpointUrl(), $delivery->getStatus(), $delivery->getAttempts(), $delivery->getLastError(), $delivery->getClaimToken()],
            ['d-1', 'evt-1', 'order.created', 'https://example.com/hook', WebhookDeliveryStatus::Failed, 3, 'HTTP 500', null],
        );
        Assert::same($delivery->getCreatedAt()->format('Y-m-d H:i:s.u P'), '2026-01-01 00:00:05.000000 +00:00');
        Assert::same($delivery->getLastAttemptAt()?->format('Y-m-d H:i:s.u P'), '2026-01-01 00:10:00.000000 +00:00');
    }

    public function mapsARowThatWasNeverAttempted(): void
    {
        $delivery = (new DeliveryRowMapper())->map([...self::ROW, 'status' => 'pending', 'attempts' => '0', 'last_attempt_at' => null, 'last_error' => null]);

        Assert::same([$delivery->getStatus(), $delivery->getAttempts(), $delivery->getLastAttemptAt(), $delivery->getLastError()], [WebhookDeliveryStatus::Pending, 0, null, null]);
    }

    public function mapsARowWithoutTheNullableColumns(): void
    {
        $row = self::ROW;
        unset($row['last_attempt_at'], $row['last_error']);

        $delivery = (new DeliveryRowMapper())->map($row);

        Assert::same([$delivery->getLastAttemptAt(), $delivery->getLastError()], [null, null]);
    }

    public function readsAnIntegerAStringifyingConnectionReturns(): void
    {
        Assert::same((new DeliveryRowMapper())->map([...self::ROW, 'attempts' => '12'])->getAttempts(), 12);
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('invalidProvider')]
    public function rejectsARowThatIsNotADelivery(array $change, string $message): void
    {
        try {
            (new DeliveryRowMapper())->map(array_filter([...self::ROW, ...$change], static fn(mixed $value): bool => $value !== 'unset'));
            Assert::fail('The row must be rejected');
        } catch (InvalidDeliveryRowException $e) {
            Assert::same($e->getMessage(), $message);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'no id' => [['id' => 'unset'], 'Missing or invalid column "id" in webhook delivery row'];
        yield 'id of another type' => [['id' => 7], 'Missing or invalid column "id" in webhook delivery row'];
        yield 'null event id' => [['event_id' => null], 'Missing or invalid column "event_id" in webhook delivery row'];
        yield 'no event type' => [['event_type' => 'unset'], 'Missing or invalid column "event_type" in webhook delivery row'];
        yield 'no url' => [['endpoint_url' => 'unset'], 'Missing or invalid column "endpoint_url" in webhook delivery row'];
        yield 'no status' => [['status' => 'unset'], 'Missing or invalid column "status" in webhook delivery row'];
        yield 'unknown status' => [['status' => 'sending'], 'Invalid webhook delivery status "sending"'];
        yield 'no created_at' => [['created_at' => 'unset'], 'Missing or invalid column "created_at" in webhook delivery row'];
        yield 'created_at with a fraction' => [['created_at' => '2026-01-01 00:00:05.5'], 'Invalid "created_at" datetime in webhook delivery row: 2026-01-01 00:00:05.5'];
        yield 'created_at that rolls over' => [['created_at' => '2026-02-30 00:00:00'], 'Invalid "created_at" datetime in webhook delivery row: 2026-02-30 00:00:00'];
        yield 'created_at that is not a date' => [['created_at' => 'yesterday'], 'Invalid "created_at" datetime in webhook delivery row: yesterday'];
        yield 'last_attempt_at that is not a date' => [['last_attempt_at' => 'never'], 'Invalid "last_attempt_at" datetime in webhook delivery row: never'];
        yield 'last_attempt_at of another type' => [['last_attempt_at' => 5], 'Invalid column "last_attempt_at" in webhook delivery row: expected string or null, got int'];
        yield 'last_error of another type' => [['last_error' => ['x']], 'Invalid column "last_error" in webhook delivery row: expected string or null, got array'];
        yield 'no attempts' => [['attempts' => 'unset'], 'Missing or invalid column "attempts" in webhook delivery row'];
        yield 'null attempts' => [['attempts' => null], 'Missing or invalid column "attempts" in webhook delivery row'];
        yield 'attempts that is not a number' => [['attempts' => 'three'], 'Missing or invalid column "attempts" in webhook delivery row'];
        yield 'attempts with a sign' => [['attempts' => '-1'], 'Missing or invalid column "attempts" in webhook delivery row'];
        yield 'attempts with a trailing newline' => [['attempts' => "3\n"], 'Missing or invalid column "attempts" in webhook delivery row'];
        yield 'attempts as a float' => [['attempts' => 3.0], 'Missing or invalid column "attempts" in webhook delivery row'];
        yield 'negative attempts' => [['attempts' => -1], 'Invalid webhook delivery row: Attempts must be non-negative'];
        yield 'empty event id' => [['event_id' => ''], 'Invalid webhook delivery row: Delivery eventId must not be empty'];
    }

    public function keepsTheCauseOfARejectedRow(): void
    {
        try {
            (new DeliveryRowMapper())->map([...self::ROW, 'id' => '']);
            Assert::fail('The row must be rejected');
        } catch (InvalidDeliveryRowException $e) {
            Assert::same($e->getMessage(), 'Invalid webhook delivery row: Delivery id must not be empty');
            Assert::instanceOf($e->getPrevious(), \InvalidArgumentException::class);
        }
    }

    public function formatsAMomentAsSecondsInUtc(): void
    {
        $mapper = new DeliveryRowMapper();

        Assert::same($mapper->format(new \DateTimeImmutable('2026-01-01 03:00:00.750000', new \DateTimeZone('Europe/Moscow'))), '2026-01-01 00:00:00');
    }
}
