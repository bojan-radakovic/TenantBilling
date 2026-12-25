<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Support\ApiTestCase;
use App\Tests\Support\Database;
use App\Tests\Support\Worker;
use App\Usage\StoreUsageEvents;
use App\Usage\UsageEventStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

final class UsageEventsTest extends ApiTestCase
{
    public function testAcceptedEventsAreCounted(): void
    {
        $this->send([self::event('a', 5), self::event('b', 7)]);
        self::assertSame(['units' => 0, 'events' => 0], $this->usage(), 'nothing is stored before the worker runs');

        $this->work(2);

        self::assertSame(['units' => 12, 'events' => 2], $this->usage());
    }

    public function testRepeatedEventsAreCountedOnce(): void
    {
        $this->send([self::event('a', 5, '-1 hour'), self::event('a', 5, '-1 hour')]);
        $this->send([self::event('a', 5, '-1 hour'), self::event('b', 7)]);
        $this->work(2);

        self::assertSame(['units' => 12, 'events' => 2], $this->usage(['-1 hour', '-1 minute']));
        self::assertSame(0, $this->rows('event_conflicts'));
    }

    public function testFirstEventStaysWhenItsIdIsUsedAgain(): void
    {
        $first = self::event('a', 5, '-1 hour');
        $this->send([$first]);
        $this->work(1);
        foreach ([1, 2] as $time) {
            $this->send([['quantity' => 6] + $first, self::event('b'.$time)]);
        }
        $this->work(3);

        self::assertSame(5, Database::owner()->fetchOne("SELECT quantity FROM usage_events WHERE event_id = 'a'"));
        self::assertSame(
            [['event_id' => 'a', 'quantity' => 6]],
            Database::owner()->fetchAllAssociative('SELECT event_id, quantity FROM event_conflicts'),
        );
    }

    /** Or two requests with the same events in different orders could wait for each other. */
    public function testEventsAreStoredInTheOrderOfTheirIds(): void
    {
        $this->send([self::event('c'), self::event('a'), self::event('b')]);
        $this->work(3);

        // ctid is the place in the table, so in a new table it shows the order of writing.
        self::assertSame(
            ['a', 'b', 'c'],
            Database::owner()->fetchFirstColumn('SELECT event_id FROM usage_events ORDER BY ctid'),
        );
    }

    /** Before PostgreSQL has statistics about the table, a bad plan would read all of them for every message. */
    public function testStoringDoesNotReadAllEventsOfTheTenant(): void
    {
        $owner = Database::owner();
        $owner->executeStatement(
            "INSERT INTO usage_events (tenant_id, event_id, occurred_at, quantity, billing_month, received_at)
             SELECT ?, 'old-' || n, now(), 1, date_trunc('month', now()), now() FROM generate_series(1, 20000) n",
            [$this->tenant['id']],
        );
        $owner->executeQuery("SELECT pg_clear_relation_stats('public', 'usage_events'), pg_clear_attribute_stats('public', 'usage_events', attname, false) FROM pg_attribute WHERE attrelid = 'usage_events'::regclass AND attnum > 0");
        $connection = self::getContainer()->get(Connection::class);
        $read = static function () use ($connection): int {
            $connection->executeQuery('SELECT pg_stat_force_next_flush()');
            $rows = $connection->fetchOne("SELECT seq_tup_read + (SELECT sum(idx_tup_read) FROM pg_stat_user_indexes i WHERE i.relid = t.relid) FROM pg_stat_user_tables t WHERE relname = 'usage_events'");
            \assert(is_numeric($rows));

            return (int) $rows;
        };
        $before = $read();

        $events = array_map(static fn (int $n): array => self::event('new-'.$n), range(1, 100));
        self::getContainer()->get(UsageEventStore::class)->store(
            new StoreUsageEvents($this->tenant['id'], '2027-01-01T00:00:00Z', $events),
        );

        self::assertLessThan(1000, $read() - $before);
    }

    public function testSameEventIdOfAnotherTenantIsAnotherEvent(): void
    {
        $b = $this->createTenant('B');
        $this->send([self::event('a', 5)]);
        $this->call('POST', '/usage-events', 202, json_encode(['events' => [self::event('a', 9)]], \JSON_THROW_ON_ERROR), $b['apiKey']);
        $this->work(2);

        self::assertSame(['units' => 5, 'events' => 1], $this->usage());
        self::assertSame(0, $this->rows('event_conflicts'));
    }

    public function testUsageOfAnotherTenantIsNotFound(): void
    {
        $b = $this->createTenant('B');

        $other = $this->call('GET', "/tenants/{$b['id']}/usage?month=2027-01", 404);
        $missing = $this->call('GET', '/tenants/999999/usage?month=2027-01', 404);

        self::assertSame($missing, $other, 'the answer must not tell that the tenant exists');
    }

    public function testMonthsAreInUtc(): void
    {
        $month = new \DateTimeImmutable('first day of last month midnight', new \DateTimeZone('UTC'));
        $this->send([
            // Both are in the other month on the clock of the sender.
            ['event_id' => 'first', 'occurred_at' => $month->setTimezone(new \DateTimeZone('-05:00'))->format(\DATE_RFC3339), 'quantity' => 1],
            ['event_id' => 'before', 'occurred_at' => $month->modify('-1 second')->setTimezone(new \DateTimeZone('+05:00'))->format(\DATE_RFC3339), 'quantity' => 10],
        ]);
        $this->work(2);

        self::assertSame(1, $this->month($month)['units']);
        self::assertSame(10, $this->month($month->modify('-1 month'))['units']);
        self::assertSame(
            ['before' => $month->modify('-1 month')->format('Y-m-d'), 'first' => $month->format('Y-m-d')],
            Database::owner()->fetchAllKeyValue('SELECT event_id, billing_month FROM usage_events ORDER BY event_id'),
        );
    }

    public function testLateEventIsBilledInTheFirstOpenMonth(): void
    {
        Database::owner()->executeStatement("UPDATE tenants SET closed_through = date_trunc('month', now() AT TIME ZONE 'UTC')");
        $this->send([self::event('late')]);
        $this->work(1);

        self::assertTrue(Database::owner()->fetchOne(
            "SELECT billing_month = date_trunc('month', now() AT TIME ZONE 'UTC') + interval '1 month' FROM usage_events",
        ));
        self::assertSame(1, $this->usage()['units'], 'it is still the usage of its own month');
    }

    public function testStoringWaitsWhileTheMonthIsBeingClosed(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("SET lock_timeout = '200ms'");
        $owner = Database::owner();
        $owner->beginTransaction();
        try {
            $owner->executeQuery('SELECT 1 FROM tenants WHERE id = ? FOR NO KEY UPDATE', [$this->tenant['id']]);

            $this->expectException(DriverException::class);
            $this->expectExceptionMessage('lock timeout');
            self::getContainer()->get(UsageEventStore::class)->store(
                new StoreUsageEvents($this->tenant['id'], '2027-01-01T00:00:00Z', [self::event('a')]),
            );
        } finally {
            $owner->rollBack();
        }
    }

    public function testThousandEventsAreAccepted(): void
    {
        $events = array_map(static fn (int $i): array => self::event("e$i"), range(1, 1000));
        $this->send($events);
        $this->work(1000);

        $this->send([...$events, self::event('one more')], 422);
    }

    #[DataProvider('badBodies')]
    public function testBadRequestIsRefusedAsWhole(string $body, int $status, ?string $path = null): void
    {
        $problem = $this->call('POST', '/usage-events', $status, $body);

        $errors = $problem['errors'] ?? [['path' => null]];
        self::assertIsArray($errors);
        self::assertSame([$path], array_column($errors, 'path'));
        self::assertSame(0, Worker::waiting());
    }

    /** @return iterable<string, array{string, int, 2?: string}> */
    public static function badBodies(): iterable
    {
        $good = self::event('good');
        $with = static fn (mixed $event): string => json_encode(['events' => [$good, $event]], \JSON_THROW_ON_ERROR);
        $time = static fn (string $time): string => $with(['occurred_at' => $time] + $good);

        yield 'no JSON' => ['{', 400];
        yield 'too large' => [str_repeat(' ', 1_000_001), 413];
        yield 'a number' => ['5', 422, ''];
        yield 'no events' => ['{}', 422, '[events]'];
        yield 'an empty list' => ['{"events": []}', 422, '[events]'];
        yield 'an object as list' => ['{"events": {"a": 1}}', 422, '[events]'];
        yield 'null' => ['null', 422, ''];
        yield 'null as list' => ['{"events": null}', 422, '[events]'];
        yield 'an empty time' => [$time(''), 422, '[events][1][occurred_at]'];
        yield 'an event that is null' => [$with(null), 422, '[events][1]'];
        yield 'an event that is a number' => [$with(5), 422, '[events][1]'];
        yield 'an unknown field' => [$with($good + ['price' => 0]), 422, '[events][1][price]'];
        yield 'a missing field' => [$with(['event_id' => 'x', 'quantity' => 1]), 422, '[events][1][occurred_at]'];
        yield 'an empty id' => [$with(['event_id' => ''] + $good), 422, '[events][1][event_id]'];
        yield 'an id with a line break' => [$with(['event_id' => "a\n"] + $good), 422, '[events][1][event_id]'];
        yield 'an id that is too long' => [$with(['event_id' => str_repeat('a', 101)] + $good), 422, '[events][1][event_id]'];
        yield 'quantity zero' => [$with(['quantity' => 0] + $good), 422, '[events][1][quantity]'];
        yield 'quantity as text' => [$with(['quantity' => '1'] + $good), 422, '[events][1][quantity]'];
        yield 'a fraction' => [$with(['quantity' => 1.5] + $good), 422, '[events][1][quantity]'];
        yield 'quantity null' => [$with(['quantity' => null] + $good), 422, '[events][1][quantity]'];
        yield 'a huge quantity' => [$with(['quantity' => 1_000_000_001] + $good), 422, '[events][1][quantity]'];
        yield 'time null' => [$with(['occurred_at' => null] + $good), 422, '[events][1][occurred_at]'];
        yield 'words as time' => [$time('yesterday'), 422, '[events][1][occurred_at]'];
        yield 'no offset' => [$time('2027-01-01T00:00:00'), 422, '[events][1][occurred_at]'];
        yield '30 February' => [$time(gmdate('Y').'-02-30T00:00:00Z'), 422, '[events][1][occurred_at]'];
        yield 'too old' => [$with(self::event('x', 1, '-91 days')), 422, '[events][1][occurred_at]'];
        yield 'in the future' => [$with(self::event('x', 1, '+6 minutes')), 422, '[events][1][occurred_at]'];
    }

    public function testEventBeforeTheFirstPriceIsRefused(): void
    {
        Database::owner()->executeStatement("UPDATE price_plans SET valid_from = date_trunc('month', now() AT TIME ZONE 'UTC')");
        $lastMonth = new \DateTimeImmutable('first day of this month midnight', new \DateTimeZone('UTC'))->modify('-1 second');

        $this->send([['occurred_at' => $lastMonth->format(\DATE_RFC3339)] + self::event('a')], 422);
    }

    #[DataProvider('badMonths')]
    public function testBadMonthIsRefused(string $query): void
    {
        $this->call('GET', "/tenants/{$this->tenant['id']}/usage$query", 422);
    }

    /** @return iterable<string, array{string}> */
    public static function badMonths(): iterable
    {
        yield 'missing' => [''];
        yield 'month 13' => ['?month=2027-13'];
        yield 'a day' => ['?month=2027-01-01'];
        yield 'a line break' => ['?month=2027-01%0A'];
    }

    /** Runs the worker until this many events are stored and nothing waits. */
    private function work(int $events): void
    {
        Worker::runUntil(self::bootedKernel(), fn (): bool => $events === $this->rows('usage_events') && 0 === Worker::waiting());
    }

    private function rows(string $table): mixed
    {
        return Database::owner()->fetchOne("SELECT count(*) FROM $table");
    }

    /**
     * @param list<string> $times the events can be in two months when a test runs at midnight
     *
     * @return array{units: int, events: int}
     */
    private function usage(array $times = ['-1 minute']): array
    {
        $sum = ['units' => 0, 'events' => 0];
        foreach (array_unique(array_map(static fn (string $time): string => gmdate('Y-m-01', (int) strtotime($time)), $times)) as $month) {
            $usage = $this->month(new \DateTimeImmutable($month));
            $sum = ['units' => $sum['units'] + $usage['units'], 'events' => $sum['events'] + $usage['events']];
        }

        return $sum;
    }

    /** @return array{units: int, events: int} */
    private function month(\DateTimeImmutable $month): array
    {
        $usage = $this->call('GET', "/tenants/{$this->tenant['id']}/usage?month=".$month->format('Y-m'), 200);
        self::assertIsInt($usage['units']);
        self::assertIsInt($usage['events']);

        return ['units' => $usage['units'], 'events' => $usage['events']];
    }
}
