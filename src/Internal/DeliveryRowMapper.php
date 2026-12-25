<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Internal;

use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\WebhooksPdo\Exception\InvalidDeliveryRowException;

/**
 * @internal
 */
final readonly class DeliveryRowMapper
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<array-key, mixed> $row
     */
    public function map(array $row): WebhookDelivery
    {
        $status = WebhookDeliveryStatus::tryFrom($this->string(row: $row, column: 'status'));

        if ($status === null) {
            throw new InvalidDeliveryRowException(sprintf('Invalid webhook delivery status "%s"', $this->string(row: $row, column: 'status')));
        }

        try {
            return new WebhookDelivery(
                id: $this->string(row: $row, column: 'id'),
                eventId: $this->string(row: $row, column: 'event_id'),
                eventType: $this->string(row: $row, column: 'event_type'),
                endpointUrl: $this->string(row: $row, column: 'endpoint_url'),
                status: $status,
                createdAt: $this->parse(value: $this->string(row: $row, column: 'created_at'), column: 'created_at'),
                attempts: $this->integer(row: $row, column: 'attempts'),
                lastAttemptAt: $this->nullableDateTime(row: $row, column: 'last_attempt_at'),
                lastError: $this->nullableString(row: $row, column: 'last_error'),
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidDeliveryRowException(message: sprintf('Invalid webhook delivery row: %s', $e->getMessage()), previous: $e);
        }
    }

    /**
     * Serializes a moment in the storage format: seconds, in UTC.
     */
    public function format(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME_FORMAT);
    }

    private function parse(string $value, string $column): \DateTimeImmutable
    {
        $dateTime = \DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $value, new \DateTimeZone('UTC'));

        if (!$dateTime instanceof \DateTimeImmutable || $dateTime->format(self::DATETIME_FORMAT) !== $value) {
            throw new InvalidDeliveryRowException(sprintf('Invalid "%s" datetime in webhook delivery row: %s', $column, $value));
        }

        return $dateTime;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function string(array $row, string $column): string
    {
        if (!isset($row[$column]) || !\is_string($row[$column])) {
            throw new InvalidDeliveryRowException(sprintf('Missing or invalid column "%s" in webhook delivery row', $column));
        }

        return $row[$column];
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function nullableString(array $row, string $column): ?string
    {
        if (!isset($row[$column])) {
            return null;
        }

        if (!\is_string($row[$column])) {
            throw new InvalidDeliveryRowException(sprintf('Invalid column "%s" in webhook delivery row: expected string or null, got %s', $column, get_debug_type($row[$column])));
        }

        return $row[$column];
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function nullableDateTime(array $row, string $column): ?\DateTimeImmutable
    {
        $value = $this->nullableString(row: $row, column: $column);

        return $value === null ? null : $this->parse(value: $value, column: $column);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function integer(array $row, string $column): int
    {
        if (isset($row[$column]) && \is_int($row[$column])) {
            return $row[$column];
        }

        if (isset($row[$column]) && \is_string($row[$column]) && preg_match('/^\d+\z/', $row[$column]) === 1) {
            return (int) $row[$column];
        }

        throw new InvalidDeliveryRowException(sprintf('Missing or invalid column "%s" in webhook delivery row', $column));
    }
}
