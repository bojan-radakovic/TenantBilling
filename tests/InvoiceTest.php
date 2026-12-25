<?php

declare(strict_types=1);

namespace App\Tests;

use App\Billing\Month;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\Database;
use App\Usage\StoreUsageEvents;
use App\Usage\UsageEventStore;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class InvoiceTest extends ApiTestCase
{
    /** @var array{id: int, apiKey: string} */
    private array $payer;

    protected function setUp(): void
    {
        parent::setUp();
        // 1,000 units are included, and 1,000 more cost 1.00 EUR.
        $this->payer = $this->createTenant('Payer', 1000, 100);
    }

    public function testLateEventsArePaidAtThePriceOfTheirMonthOnTheNextInvoice(): void
    {
        $this->store($this->payer['id'], [['a', 4, 700], ['b', 4, 299]]);
        $this->close(4);
        // The price is ten times as high from the next month on.
        Database::owner()->insert('price_plans', [
            'tenant_id' => $this->payer['id'], 'valid_from' => self::day(3), 'included_units' => 0, 'price_per_1000' => 1000,
        ]);
        // Late: 1 included unit is left, and 5 units cost half a cent. The earlier events are sent again too.
        $this->store($this->payer['id'], [['a', 4, 700], ['late', 4, 6], ['c', 3, 2000]]);
        $this->close(3);

        $invoices = $this->call('GET', "/tenants/{$this->payer['id']}/invoices", 200, key: $this->payer['apiKey'])['invoices'];
        self::assertIsArray($invoices);
        self::assertSame([self::month(3), self::month(4)], array_column($invoices, 'month'));
        self::assertSame([2001, 0], array_column($invoices, 'total'));

        $ids = array_column($invoices, 'id');
        self::assertIsInt($ids[0]);
        self::assertSame([
            'id' => $ids[0], 'month' => self::month(3), 'currency' => 'EUR', 'total' => 2001,
            'lines' => [
                ['usage_month' => self::month(4), 'units' => 6, 'amount' => 1],
                ['usage_month' => self::month(3), 'units' => 2000, 'amount' => 2000],
            ],
        ], $this->call('GET', "/invoices/$ids[0]", 200, key: $this->payer['apiKey']));
    }

    public function testInvoiceOfAnotherTenantIsNotFound(): void
    {
        $this->close(4);
        $id = Database::owner()->fetchOne('SELECT id FROM invoices WHERE tenant_id = ?', [$this->payer['id']]);
        self::assertIsInt($id);

        $other = $this->call('GET', "/invoices/$id", 404);
        self::assertSame($this->call('GET', '/invoices/999999', 404), $other);
        $this->call('GET', "/tenants/{$this->payer['id']}/invoices", 404);
        $this->call('GET', "/invoices/$id", 200, key: $this->payer['apiKey']);
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->store($this->payer['id'], [['a', 4, 5000]]);
        self::assertStringContainsString('2 invoices made', $this->close(4));
        $this->store($this->payer['id'], [['late', 4, 5000]]);
        self::assertStringContainsString('0 invoices made', $this->close(4));

        self::assertSame([400], $this->totals($this->payer['id']));
    }

    public function testFailedTenantStopsNobodyAndLeavesNothing(): void
    {
        $broken = $this->createTenant('Broken');
        $last = $this->createTenant('Last');
        $this->store($broken['id'], [['a', 4, 1]]);
        // The invoice is built, and then its plan is missing.
        Database::owner()->executeStatement("UPDATE price_plans SET valid_from = '2099-01-01' WHERE tenant_id = ?", [$broken['id']]);

        self::assertStringContainsString('3 invoices made, 1 tenants failed', $this->close(4, 1));
        self::assertSame([], $this->totals($broken['id']));
        self::assertSame([0], $this->totals($last['id']));

        Database::owner()->executeStatement('UPDATE price_plans SET valid_from = ? WHERE tenant_id = ?', [self::day(4), $broken['id']]);
        self::assertStringContainsString('1 invoices made, 0 tenants failed', $this->close(4));
    }

    public function testMonthsAreClosedInOrderAndOnlyWhenTheyHaveEnded(): void
    {
        self::assertStringContainsString('2 tenants failed', $this->close(3, 1));
        $this->close(0, 2);
        $this->closeName('2027-1', 2);

        self::assertSame(0, Database::owner()->fetchOne('SELECT count(*) FROM invoices'));
    }

    public function testInvoiceHasEventsThatWereBeingStoredWhenClosingStarted(): void
    {
        $output = $this->closeInAnotherProcessDuring(function (): void {
            // As UsageEventStore does it: lock the tenant, and then store.
            Database::owner()->executeQuery('SELECT 1 FROM tenants WHERE id = ? FOR SHARE', [$this->payer['id']]);
            Database::owner()->insert('usage_events', [
                'tenant_id' => $this->payer['id'], 'event_id' => 'a', 'occurred_at' => self::day(4), 'quantity' => 3000,
                'billing_month' => self::day(4), 'received_at' => self::day(4),
            ]);
        });

        self::assertStringContainsString('0 tenants failed', $output);
        self::assertSame([200], $this->totals($this->payer['id']));
    }

    public function testMonthThatSomebodyElseIsClosingIsNoError(): void
    {
        $output = $this->closeInAnotherProcessDuring(function (): void {
            Database::owner()->executeStatement(
                'UPDATE tenants SET closed_through = ? WHERE id = ?',
                [self::day(4), $this->payer['id']],
            );
        });

        self::assertStringContainsString('1 invoices made, 0 tenants failed', $output);
        self::assertSame([], $this->totals($this->payer['id']));
    }

    /**
     * Whatever the order of events, closings and prices: the lines of a month always add up to one charge for all its
     * events, and no event is billed twice or not at all.
     */
    public function testRandomEventsAndClosingsAddUp(): void
    {
        $seed = random_int(1, 1_000_000);
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $id = $this->payer['id'];
        /** @var array<int, array{int, int}> $plans by months ago */
        $plans = [4 => [1000, 100]];
        foreach ([3, 2, 1] as $ago) {
            $plans[$ago] = [$random->getInt(0, 3000), $random->getInt(0, 2000)];
            Database::owner()->insert('price_plans', [
                'tenant_id' => $id, 'valid_from' => self::day($ago), 'included_units' => $plans[$ago][0], 'price_per_1000' => $plans[$ago][1],
            ]);
        }

        /** @var array<string, array{string, int, int}> $sent */
        $sent = [];
        foreach ([4, 3, 2, 1] as $closing) {
            for ($batch = $random->getInt(1, 8); $batch > 0; --$batch) {
                $events = [];
                for ($i = $random->getInt(1, 20); $i > 0; --$i) {
                    $name = 'e'.$random->getInt(1, 400); // some are sent again
                    $events[] = $sent[$name] ??= [$name, $random->getInt(1, 4), $random->getInt(1, 700)];
                }
                $this->store($id, $events);
            }
            $this->close($closing);
        }

        $expected = [];
        foreach ($plans as $ago => [$included, $price]) {
            $units = array_sum(array_map(static fn (array $event): int => $event[1] === $ago ? $event[2] : 0, $sent));
            $expected[self::day($ago)] = [
                'units' => $units,
                'amount' => intdiv(2 * max(0, $units - $included) * $price + 1000, 2000), // half up
            ];
        }
        self::assertSame($expected, Database::owner()->fetchAllAssociativeIndexed(
            'SELECT usage_month, sum(units)::bigint AS units, sum(amount)::bigint AS amount
             FROM invoice_lines WHERE tenant_id = ? GROUP BY usage_month ORDER BY usage_month',
            [$id],
        ), "seed $seed");
        self::assertSame(0, Database::owner()->fetchOne(
            'SELECT count(*) FROM invoices i WHERE total <> (SELECT sum(amount) FROM invoice_lines WHERE invoice_id = i.id)',
        ), "seed $seed");
    }

    /**
     * Closes the month while a transaction is open, and commits it when the closing waits for it.
     *
     * @param callable(): void $work what the open transaction does
     */
    private function closeInAnotherProcessDuring(callable $work): string
    {
        $owner = Database::owner();
        $owner->beginTransaction();
        $work();
        $log = (string) tempnam(sys_get_temp_dir(), 'close');
        $process = proc_open(
            [\PHP_BINARY, 'bin/console', 'app:invoices:close-month', self::month(4)],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            \dirname(__DIR__),
        );
        self::assertIsResource($process);
        $waits = false;
        for ($i = 0; $i < 500 && !$waits; ++$i) {
            usleep(20_000);
            $waits = 0 < $owner->fetchOne('SELECT count(*) FROM pg_locks WHERE NOT granted');
        }
        $owner->commit();
        proc_close($process);
        $output = (string) file_get_contents($log);
        self::assertTrue($waits, 'The closing did not wait: '.$output);

        return $output;
    }

    /** @param list<array{string, int, int}> $events id, months ago, quantity */
    private function store(int $tenant, array $events): void
    {
        self::assertNotEmpty($events);
        self::getContainer()->get(UsageEventStore::class)->store(new StoreUsageEvents($tenant, gmdate('Y-m-d\TH:i:s\Z'), array_map(
            static fn (array $event): array => [
                'event_id' => $event[0], 'occurred_at' => self::day($event[1]).'T12:00:00Z', 'quantity' => $event[2],
            ],
            $events,
        )));
    }

    private function close(int $monthsAgo, int $exitCode = 0): string
    {
        return $this->closeName(self::month($monthsAgo), $exitCode);
    }

    private function closeName(string $month, int $exitCode): string
    {
        $tester = new CommandTester(new Application(self::bootedKernel())->find('app:invoices:close-month'));
        $tester->execute(['month' => $month], ['capture_stderr_separately' => true]);
        self::assertSame($exitCode, $tester->getStatusCode(), $tester->getErrorOutput());

        return $tester->getDisplay();
    }

    /** @return list<mixed> */
    private function totals(int $tenant): array
    {
        return Database::owner()->fetchFirstColumn('SELECT total FROM invoices WHERE tenant_id = ? ORDER BY month', [$tenant]);
    }

    private static function day(int $monthsAgo): string
    {
        return Month::current()->modify("-$monthsAgo months")->format('Y-m-d');
    }

    private static function month(int $monthsAgo): string
    {
        return substr(self::day($monthsAgo), 0, 7);
    }
}
