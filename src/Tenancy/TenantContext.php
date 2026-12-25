<?php

declare(strict_types=1);

namespace App\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The only way to work with the data of a tenant.
 *
 * The policies of the database compare every row with app.tenant_id. It is set for one transaction, so
 * a worker that lives long cannot carry the tenant of one message into the next.
 */
final readonly class TenantContext
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $registry,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(int $tenantId, callable $work): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('The work for a tenant needs a transaction of its own.');
        }

        // The entity manager answers from its memory, which the policies do not protect.
        $this->entityManager->clear();
        try {
            return $this->connection->transactional(function () use ($tenantId, $work): mixed {
                $this->connection->executeStatement(
                    "SELECT set_config('app.tenant_id', ?, true)",
                    [(string) $tenantId],
                );
                $result = $work();
                $this->entityManager->flush();

                return $result;
            });
        } finally {
            if ($this->entityManager->isOpen()) {
                $this->entityManager->clear();
            } else {
                // A failed flush closes it, and the next tenant needs a working one.
                $this->registry->resetManager();
            }
        }
    }
}
