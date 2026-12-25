<?php

declare(strict_types=1);

namespace App\Usage;

/** The events of one request. They are stored together or not at all. */
final readonly class StoreUsageEvents
{
    /**
     * @param non-empty-list<array{event_id: string, occurred_at: string, quantity: int}> $events
     */
    public function __construct(
        public int $tenantId,
        public string $receivedAt,
        public array $events,
    ) {
    }
}
