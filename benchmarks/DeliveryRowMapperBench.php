<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Benchmarks;

use Rasuvaeff\WebhooksPdo\Internal\DeliveryRowMapper;
use Testo\Bench;

final class DeliveryRowMapperBench
{
    #[Bench(
        callables: [
            'attempted' => [self::class, 'mapAttempted'],
        ],
        calls: 1_000,
        iterations: 10,
    )]
    public static function mapFresh(): mixed
    {
        return (new DeliveryRowMapper())->map([
            'id' => '5f2b9c0e7a1d4c3b8e6f0a9d2c4b6e8f',
            'event_id' => 'evt-42',
            'event_type' => 'order.paid',
            'endpoint_url' => 'https://shop.example/hook',
            'status' => 'pending',
            'created_at' => '2026-01-01 12:00:00',
            'attempts' => 0,
            'last_attempt_at' => null,
            'last_error' => null,
        ]);
    }

    public static function mapAttempted(): mixed
    {
        return (new DeliveryRowMapper())->map([
            'id' => '5f2b9c0e7a1d4c3b8e6f0a9d2c4b6e8f',
            'event_id' => 'evt-42',
            'event_type' => 'order.paid',
            'endpoint_url' => 'https://flaky.example/hook?tenant=7',
            'status' => 'failed',
            'created_at' => '2026-01-01 12:00:00',
            'attempts' => '5',
            'last_attempt_at' => '2026-01-01 13:10:00',
            'last_error' => 'HTTP 503 Service Unavailable',
        ]);
    }
}
