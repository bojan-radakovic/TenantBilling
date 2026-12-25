<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\PricePlan;
use App\Entity\Tenant;
use App\Tenancy\TenantContext;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PricePlanTest extends ApiTestCase
{
    public function testOperatorSetsAndCorrectsFuturePrice(): void
    {
        $month = gmdate('Y-m', (int) strtotime('first day of next month'));
        $plan = $this->put($month, 1000, 40);
        self::assertSame(
            ['tenant_id' => $this->tenant['id'], 'month' => $month, 'currency' => 'EUR', 'included_units' => 1000, 'price_per_1000' => 40],
            $plan,
        );
        $this->put($month, 1000, 50);
        $this->put($month, 1000, 50); // no change, so nothing to write down

        self::assertSame(
            [['included_units' => 1000, 'price_per_1000' => 50]],
            Database::owner()->fetchAllAssociative(
                'SELECT included_units, price_per_1000 FROM price_plans WHERE valid_from = ?',
                [$month.'-01'],
            ),
        );
        $value = static fn (int $price): array => ['valid_from' => $month.'-01', 'included_units' => 1000, 'price_per_1000' => $price];
        self::assertEquals([
            ['actor' => 'operator', 'old' => null, 'new' => $value(40)],
            ['actor' => 'operator', 'old' => $value(40), 'new' => $value(50)],
        ], \array_slice($this->audit(), 1));
    }

    public function testFirstPlanIsInTheHistoryToo(): void
    {
        $audit = $this->audit();

        self::assertCount(1, $audit);
        self::assertSame('console', $audit[0]['actor']);
        self::assertNull($audit[0]['old']);
    }

    public function testRefusedChangeLeavesNoHistory(): void
    {
        $this->put('2000-01', 1, 1, 422);
        $this->put(gmdate('Y-m'), 1, 1, 422);
        $this->call('PUT', '/tenants/999/price-plans/2099-01', 404, '{"included_units": 1, "price_per_1000": 1}', self::OPERATOR);

        self::assertCount(1, $this->audit());
    }

    #[DataProvider('badBodies')]
    public function testBadPriceIsRefused(string $body, string $path): void
    {
        $problem = $this->call('PUT', "/tenants/{$this->tenant['id']}/price-plans/2099-01", 422, $body, self::OPERATOR);

        self::assertIsArray($problem['errors']);
        self::assertSame([$path], array_column($problem['errors'], 'path'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function badBodies(): iterable
    {
        yield 'negative price' => ['{"included_units": 0, "price_per_1000": -1}', '[price_per_1000]'];
        yield 'a fraction' => ['{"included_units": 0, "price_per_1000": 0.4}', '[price_per_1000]'];
        yield 'null' => ['{"included_units": null, "price_per_1000": 1}', '[included_units]'];
        yield 'missing' => ['{"price_per_1000": 1}', '[included_units]'];
        yield 'too high' => ['{"included_units": 0, "price_per_1000": 1000000001}', '[price_per_1000]'];
    }

    public function testTenantCannotSetPrices(): void
    {
        $b = $this->createTenant('B');
        foreach ([$this->tenant['id'], $b['id'], 999] as $id) {
            $this->call('PUT', "/tenants/$id/price-plans/2099-01", 403, '{"included_units": 1, "price_per_1000": 0}');
        }

        self::assertSame(2, Database::owner()->fetchOne('SELECT count(*) FROM price_plans'));
    }

    public function testOperatorIsNoTenant(): void
    {
        $this->call('GET', "/tenants/{$this->tenant['id']}/usage?month=2027-01", 403, key: self::OPERATOR);
        $this->call('GET', "/tenants/{$this->tenant['id']}/invoices", 403, key: self::OPERATOR);
        $this->call('GET', '/invoices/1', 403, key: self::OPERATOR);
        $this->call('POST', '/usage-events', 403, '{}', self::OPERATOR);
    }

    #[DataProvider('statements')]
    public function testHistoryAndInvoicesCannotBeChanged(string $sql): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('permission denied');

        self::getContainer()->get(TenantContext::class)->run(
            $this->tenant['id'],
            static fn (): int|string => self::getContainer()->get(Connection::class)->executeStatement($sql),
        );
    }

    /** @return iterable<array{string}> */
    public static function statements(): iterable
    {
        foreach (['price_audit' => 'actor', 'invoices' => 'total', 'invoice_lines' => 'amount', 'usage_events' => 'quantity'] as $table => $column) {
            yield ["UPDATE $table SET $column = $column"];
            yield ["DELETE FROM $table"];
        }
        yield ['DELETE FROM price_plans'];
        yield ['UPDATE price_plans SET valid_from = valid_from'];
    }

    /** Half a cent is rounded up, and only once for the whole month. */
    #[DataProvider('charges')]
    public function testCharge(int $units, int $included, int $price, int $expected): void
    {
        $now = new \DateTimeImmutable();
        $plan = new PricePlan(new Tenant(1, 'A', 'EUR', '', $now, $now), $now, $included, $price);

        self::assertSame($expected, $plan->charge($units)->getMinorAmount()->toInt());
    }

    /** @return iterable<string, array{int, int, int, int}> */
    public static function charges(): iterable
    {
        yield 'nothing used' => [0, 1000, 40, 0];
        yield 'all included' => [1000, 1000, 40, 0];
        yield 'one unit more is less than half a cent' => [1001, 1000, 40, 0];
        yield 'just under half a cent' => [1012, 1000, 40, 0];
        yield 'half a cent' => [500, 0, 1, 1];
        yield 'one and a half' => [1500, 0, 1, 2];
        yield 'a million units' => [1_001_000, 1000, 40, 40_000];
        yield 'more than a float can hold' => [9_007_199_254_740_993, 0, 1000, 9_007_199_254_740_993];
    }

    /** @return array<mixed> */
    private function put(string $month, int $units, int $price, int $status = 200): array
    {
        return $this->call(
            'PUT',
            "/tenants/{$this->tenant['id']}/price-plans/$month",
            $status,
            json_encode(['included_units' => $units, 'price_per_1000' => $price], \JSON_THROW_ON_ERROR),
            self::OPERATOR,
        );
    }

    /** @return list<array{actor: mixed, old: mixed, new: mixed}> */
    private function audit(): array
    {
        $decode = static fn (mixed $json): mixed => \is_string($json) ? json_decode($json, true) : null;

        return array_map(
            static fn (array $row): array => ['actor' => $row['actor'], 'old' => $decode($row['old_value']), 'new' => $decode($row['new_value'])],
            Database::owner()->fetchAllAssociative('SELECT * FROM price_audit ORDER BY id'),
        );
    }
}
