<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Support\ApiTestCase;
use App\Tests\Support\Database;
use App\Tests\Support\Worker;

final class FailedMessagesTest extends ApiTestCase
{
    public function testMessageThatKeepsFailingCanBeListedAndReplayed(): void
    {
        $owner = Database::owner();
        $this->send([self::event('a', 5)]);

        $owner->executeStatement('REVOKE INSERT ON usage_events FROM billing_app');
        try {
            Worker::runUntil(self::bootedKernel(), static fn (): bool => 1 === $owner->fetchOne('SELECT count(*) FROM failed_messages'));
        } finally {
            $owner->executeStatement('GRANT INSERT ON usage_events TO billing_app');
        }
        self::assertSame(0, $owner->fetchOne('SELECT count(*) FROM usage_events'));
        $list = Worker::command(self::bootedKernel(), 'messenger:failed:show');
        self::assertStringContainsString('StoreUsageEvents', $list);
        self::assertStringContainsString('permission denied', $list);

        $id = $owner->fetchOne('SELECT id FROM failed_messages');
        Worker::command(self::bootedKernel(), 'messenger:failed:retry', ['id' => [$id], '--force' => true]);

        self::assertSame(5, $owner->fetchOne('SELECT quantity FROM usage_events'));
        self::assertSame(0, $owner->fetchOne('SELECT count(*) FROM failed_messages'));
    }
}
