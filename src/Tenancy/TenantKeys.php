<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Entity\Tenant;
use App\Entity\TenantKey;
use App\Security\ApiKey;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class TenantKeys
{
    public function __construct(private EntityManagerInterface $entityManager, private TenantContext $context)
    {
    }

    /** @return array{id: int, apiKey: string} the key is not stored and cannot be shown again */
    public function create(int $tenantId): array
    {
        $apiKey = ApiKey::generate('tb_');
        $key = $this->context->run($tenantId, function () use ($tenantId, $apiKey): TenantKey {
            $key = new TenantKey($this->lock($tenantId), ApiKey::hash($apiKey), new \DateTimeImmutable());
            $this->entityManager->persist($key);

            return $key;
        });
        \assert(null !== $key->id);

        return ['id' => $key->id, 'apiKey' => $apiKey];
    }

    public function revoke(int $tenantId, int $keyId): void
    {
        $this->context->run($tenantId, function () use ($tenantId, $keyId): void {
            // Locked, or two calls could each revoke one of the last two keys.
            $this->lock($tenantId);
            $active = $this->entityManager->getRepository(TenantKey::class)->findBy(['revokedAt' => null], ['id' => 'ASC']);
            $key = array_find($active, static fn (TenantKey $key): bool => $key->id === $keyId);
            if (null === $key) {
                $ids = implode(', ', array_map(static fn (TenantKey $key): string => (string) $key->id, $active));

                throw new \DomainException(\sprintf('Tenant %d has no active key %d. Its active keys are: %s.', $tenantId, $keyId, $ids));
            }
            if (1 === \count($active)) {
                throw new \DomainException('This is the only active key. Create a new one first.');
            }
            $key->revoke();
        });
    }

    private function lock(int $tenantId): Tenant
    {
        return $this->entityManager->find(Tenant::class, $tenantId, LockMode::PESSIMISTIC_WRITE)
            ?? throw new \DomainException(\sprintf('Tenant %d does not exist.', $tenantId));
    }
}
