<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Entity\PricePlan;
use App\Entity\Tenant;
use App\Entity\TenantKey;
use App\Security\ApiKey;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class TenantCreator
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private TenantContext $context,
    ) {
    }

    /**
     * Creates a tenant with its first price plan, which is valid from the current month.
     *
     * @return array{id: int, apiKey: string} the key is not stored and cannot be shown again
     */
    public function create(string $name, string $currency, int $includedUnits, int $pricePer1000): array
    {
        // The id comes first, because the policies need it before the first row of the tenant.
        $id = $this->connection->fetchOne("SELECT nextval('tenants_id_seq')");
        \assert(\is_int($id));
        $apiKey = ApiKey::generate('tb_');

        $this->context->run($id, function () use ($id, $name, $currency, $includedUnits, $pricePer1000, $apiKey): void {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $month = $now->modify('first day of this month midnight');
            $tenant = new Tenant($id, $name, $currency, $month->modify('-1 month'), $now);
            $this->entityManager->persist($tenant);
            $this->entityManager->persist(new TenantKey($tenant, ApiKey::hash($apiKey), $now));
            $this->entityManager->persist(new PricePlan($tenant, $month, $includedUnits, $pricePer1000));
        });

        return ['id' => $id, 'apiKey' => $apiKey];
    }
}
