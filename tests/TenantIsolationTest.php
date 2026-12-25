<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\PricePlan;
use App\Entity\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantCreator;
use App\Tests\Support\Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TenantIsolationTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private TenantContext $context;
    private int $a;
    private int $b;

    protected function setUp(): void
    {
        Database::clean();
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->context = $container->get(TenantContext::class);
        $creator = $container->get(TenantCreator::class);
        $this->a = $creator->create('A', 'EUR', 100, 40)['id'];
        $this->b = $creator->create('B', 'USD', 200, 50)['id'];
    }

    public function testRawSqlWithoutConditionSeesOnlyItsOwnTenant(): void
    {
        self::assertSame(2, $this->countAsOwner(), 'both tenants must have a plan, or this proves nothing');
        self::assertSame([$this->a], $this->context->run($this->a, $this->visibleTenants(...)));
        self::assertSame([$this->b], $this->context->run($this->b, $this->visibleTenants(...)));
    }

    public function testRepositoryWithoutConditionSeesOnlyItsOwnTenant(): void
    {
        $units = $this->context->run($this->a, fn (): array => array_map(
            static fn (PricePlan $plan): int => $plan->includedUnits,
            $this->entityManager->getRepository(PricePlan::class)->findAll(),
        ));

        self::assertSame([100], $units);
    }

    public function testKnowingTheIdOfAnotherTenantsRowDoesNotHelp(): void
    {
        $id = Database::owner()->fetchOne('SELECT id FROM price_plans WHERE tenant_id = ?', [$this->b]);

        // Load it as B first: the entity manager must not answer from its memory afterwards.
        $find = fn (): ?PricePlan => $this->entityManager->find(PricePlan::class, $id);
        self::assertNotNull($this->context->run($this->b, $find));
        self::assertNull($this->context->run($this->a, $find));
    }

    public function testRowForAnotherTenantIsRefused(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('violates row-level security policy');

        $this->context->run($this->a, fn (): int|string => $this->connection->executeStatement(
            "INSERT INTO price_plans (tenant_id, valid_from, included_units, price_per_1000) VALUES (?, '2030-01-01', 0, 0)",
            [$this->b],
        ));
    }

    public function testQueryWithoutTenantFailsOnFreshConnection(): void
    {
        $this->connection->close();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('app.tenant_id');
        $this->visibleTenants();
    }

    public function testTenantDoesNotStayOnTheConnection(): void
    {
        $this->context->run($this->a, $this->visibleTenants(...));

        $this->expectException(DriverException::class);
        $this->visibleTenants();
    }

    public function testNextTenantWorksAfterFailedOne(): void
    {
        try {
            $this->context->run($this->a, function (): void {
                $tenant = $this->entityManager->find(Tenant::class, $this->a);
                self::assertNotNull($tenant);
                $month = new \DateTimeImmutable('2030-01-01');
                $this->entityManager->persist(new PricePlan($tenant, $month, 1, 1));
                $this->entityManager->persist(new PricePlan($tenant, $month, 2, 2));
            });
            self::fail('two plans for one month must be refused');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(2, $this->countAsOwner(), 'nothing of the failed work may stay');
        self::assertSame([$this->b], $this->context->run($this->b, $this->visibleTenants(...)));
        self::assertCount(1, $this->context->run(
            $this->b,
            fn (): array => $this->entityManager->getRepository(PricePlan::class)->findAll(),
        ));
    }

    public function testWorkForOneTenantInsideAnotherIsRefused(): void
    {
        $this->expectException(\LogicException::class);

        $this->context->run($this->a, fn (): mixed => $this->context->run($this->b, $this->visibleTenants(...)));
    }

    /** @return list<mixed> */
    private function visibleTenants(): array
    {
        return $this->connection->fetchFirstColumn('SELECT tenant_id FROM price_plans ORDER BY tenant_id');
    }

    private function countAsOwner(): mixed
    {
        return Database::owner()->fetchOne('SELECT count(*) FROM price_plans');
    }
}
