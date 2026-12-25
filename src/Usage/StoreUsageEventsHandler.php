<?php

declare(strict_types=1);

namespace App\Usage;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class StoreUsageEventsHandler
{
    public function __construct(private UsageEventStore $store)
    {
    }

    public function __invoke(StoreUsageEvents $message): void
    {
        $this->store->store($message);
    }
}
