<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Support\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CreateTenantCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        Database::clean();
    }

    public function testCreatesTenantWithPlanAndShowsKeyOnce(): void
    {
        $command = $this->execute(['name' => 'Acme', '--currency' => 'USD', '--included-units' => '1000', '--price-per-1000' => '40']);

        $command->assertCommandIsSuccessful();
        self::assertSame(1, preg_match('/tb_[0-9a-f]{64}/', $command->getDisplay(), $key));
        $row = Database::owner()->fetchAssociative(<<<'SQL'
            SELECT t.name, t.currency, k.key_hash, p.included_units, p.price_per_1000,
                   p.valid_from = date_trunc('month', now() AT TIME ZONE 'UTC')::date AS this_month,
                   t.closed_through = (p.valid_from - interval '1 month')::date AS closed_before
            FROM tenants t JOIN price_plans p ON p.tenant_id = t.id JOIN api_keys k ON k.tenant_id = t.id
            SQL);
        self::assertSame([
            'name' => 'Acme', 'currency' => 'USD', 'key_hash' => hash('sha256', $key[0] ?? ''),
            'included_units' => 1000, 'price_per_1000' => 40, 'this_month' => true, 'closed_before' => true,
        ], $row);
    }

    /** @param array<string, string> $input */
    #[DataProvider('badInput')]
    public function testBadInputCreatesNothing(array $input): void
    {
        self::assertSame(2, $this->execute($input)->getStatusCode());
        self::assertSame(0, Database::owner()->fetchOne('SELECT count(*) FROM tenants'));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function badInput(): iterable
    {
        yield 'empty name' => [['name' => ' ']];
        yield 'unknown currency' => [['name' => 'A', '--currency' => 'JPY']];
        yield 'negative units' => [['name' => 'A', '--included-units' => '-1']];
        yield 'negative price' => [['name' => 'A', '--price-per-1000' => '-1']];
    }

    /** @param array<string, string> $input */
    private function execute(array $input): CommandTester
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:tenant:create'));
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }
}
