<?php

declare(strict_types=1);

namespace App\Usage;

use App\Tenancy\TenantContext;
use Doctrine\DBAL\Connection;

/** Works with plain SQL: a duplicate is normal here, and with the ORM it would close the entity manager. */
final readonly class UsageEventStore
{
    private const string EVENTS = <<<'SQL'
        ROWS FROM (jsonb_to_recordset(:events::jsonb)
            AS (event_id text, occurred_at timestamptz, quantity bigint)) WITH ORDINALITY
            AS e (event_id, occurred_at, quantity, position)
        SQL;

    public function __construct(private Connection $connection, private TenantContext $context)
    {
    }

    public function store(StoreUsageEvents $message): void
    {
        $this->context->run($message->tenantId, function () use ($message): void {
            // Waits while the month is being closed, and makes the closing wait for this transaction.
            $closedThrough = $this->connection->fetchOne(
                'SELECT closed_through FROM tenants WHERE id = ? FOR SHARE',
                [$message->tenantId],
            );
            if (false === $closedThrough) {
                throw new \RuntimeException(\sprintf('Tenant %d does not exist.', $message->tenantId));
            }

            $values = [
                'tenant' => $message->tenantId,
                'received' => $message->receivedAt,
                'events' => json_encode($message->events, \JSON_THROW_ON_ERROR),
            ];
            // Always in the same order, or two requests with the same events could wait for each other.
            $this->connection->executeStatement(
                'INSERT INTO usage_events (tenant_id, event_id, occurred_at, quantity, billing_month, received_at)
                 SELECT :tenant, event_id, occurred_at, quantity,
                        greatest(date_trunc(\'month\', occurred_at AT TIME ZONE \'UTC\'), :closed::date + interval \'1 month\'),
                        :received
                 FROM '.self::EVENTS.'
                 ORDER BY event_id, position
                 ON CONFLICT DO NOTHING',
                $values + ['closed' => $closedThrough],
            );
            // A second statement, so it also sees what other requests stored while the first one waited.
            // LIMIT makes PostgreSQL look up each event by its key. With a plain join it read all events of the tenant
            // for every message, as long as it had no statistics about a new table.
            $this->connection->executeStatement(
                'INSERT INTO event_conflicts (tenant_id, event_id, occurred_at, quantity, received_at)
                 SELECT :tenant, e.event_id, e.occurred_at, e.quantity, :received
                 FROM '.self::EVENTS.'
                 CROSS JOIN LATERAL (
                     SELECT occurred_at, quantity FROM usage_events WHERE event_id = e.event_id LIMIT 1
                 ) stored
                 WHERE (stored.occurred_at, stored.quantity) <> (e.occurred_at, e.quantity)
                 ORDER BY e.event_id, e.position
                 ON CONFLICT DO NOTHING',
                $values,
            );
        });
    }

    /** @return array{units: int, events: int} the usage that happened in this month */
    public function usage(int $tenantId, \DateTimeImmutable $month): array
    {
        /** @var array{units: int, events: int} $usage */
        $usage = $this->context->run($tenantId, fn (): array|false => $this->connection->fetchAssociative(
            'SELECT coalesce(sum(quantity), 0)::bigint AS units, count(*) AS events
             FROM usage_events WHERE occurred_at >= ? AND occurred_at < ?',
            [$month->format('Y-m-d\TH:i:sP'), $month->modify('+1 month')->format('Y-m-d\TH:i:sP')],
        ));

        return $usage;
    }

    /** Events before the first price plan have no price. */
    public function firstDay(int $tenantId): \DateTimeImmutable
    {
        $day = $this->context->run($tenantId, fn (): mixed => $this->connection->fetchOne(
            'SELECT min(valid_from) FROM price_plans',
        ));
        \assert(\is_string($day));

        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }
}
