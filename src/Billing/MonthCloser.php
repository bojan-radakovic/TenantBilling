<?php

declare(strict_types=1);

namespace App\Billing;

use App\Entity\Invoice;
use App\Entity\PricePlan;
use App\Entity\Tenant;
use App\Tenancy\TenantContext;
use Brick\Money\Money;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MonthCloser
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private TenantContext $context,
    ) {
    }

    /** @return list<int> the tenants that still need an invoice for this month */
    public function openTenants(\DateTimeImmutable $month): array
    {
        /** @var list<int> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM tenants WHERE closed_through < ? ORDER BY id',
            [$month->format('Y-m-d')],
        );

        return $ids;
    }

    /** @return bool false when somebody else closed the month first */
    public function close(int $tenantId, \DateTimeImmutable $month): bool
    {
        return $this->context->run($tenantId, function () use ($tenantId, $month): bool {
            // Waits for events that are being stored, and new ones wait until this transaction ends.
            $tenant = $this->entityManager->find(Tenant::class, $tenantId, LockMode::PESSIMISTIC_WRITE);
            if (null === $tenant) {
                throw new \RuntimeException(\sprintf('Tenant %d does not exist.', $tenantId));
            }
            if ($tenant->closedThrough >= $month) {
                return false;
            }
            $tenant->close($month);

            $invoice = new Invoice($tenant, $month, new \DateTimeImmutable());
            foreach ($this->usage($month) as $usage) {
                $usageMonth = new \DateTimeImmutable($usage['usage_month'], new \DateTimeZone('UTC'));
                // The charge for the whole month, less what earlier invoices have. So late events use the
                // price and the included units of their own month, and rounding cannot add up.
                $amount = $this->plan($usageMonth)
                    ->charge($usage['billed_units'] + $usage['units'])
                    ->minus(Money::ofMinor($usage['billed_amount'], $tenant->currency));
                $invoice->add($usageMonth, $usage['units'], $amount);
            }
            $this->entityManager->persist($invoice);

            return true;
        });
    }

    /** @return list<array{usage_month: string, units: int, billed_units: int, billed_amount: int}> */
    private function usage(\DateTimeImmutable $month): array
    {
        /** @var list<array{usage_month: string, units: int, billed_units: int, billed_amount: int}> $usage */
        $usage = $this->connection->fetchAllAssociative(<<<'SQL'
            WITH unbilled AS (
                SELECT date_trunc('month', occurred_at AT TIME ZONE 'UTC')::date AS usage_month, quantity
                FROM usage_events WHERE billing_month = :month
                UNION ALL
                SELECT :month::date, 0 -- the invoice has a line for its own month also without usage
            ), usage AS (
                SELECT usage_month, sum(quantity)::bigint AS units FROM unbilled GROUP BY usage_month
            ), billed AS (
                SELECT usage_month, sum(units)::bigint AS units, sum(amount)::bigint AS amount
                FROM invoice_lines GROUP BY usage_month
            )
            SELECT usage_month, usage.units, coalesce(billed.units, 0) AS billed_units,
                   coalesce(billed.amount, 0) AS billed_amount
            FROM usage LEFT JOIN billed USING (usage_month)
            ORDER BY usage_month
            SQL, ['month' => $month->format('Y-m-d')]);

        return $usage;
    }

    private function plan(\DateTimeImmutable $month): PricePlan
    {
        $plan = $this->entityManager->createQuery(
            'SELECT p FROM App\Entity\PricePlan p WHERE p.validFrom <= :month ORDER BY p.validFrom DESC',
        )->setParameter('month', $month, 'date_immutable')->setMaxResults(1)->getOneOrNullResult();
        if (!$plan instanceof PricePlan) {
            throw new \RuntimeException(\sprintf('There is no price for %s.', $month->format('Y-m')));
        }

        return $plan;
    }
}
