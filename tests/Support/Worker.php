<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/** Runs the command of the worker on the real queue, inside the test. */
final class Worker
{
    /** @param callable(): bool $done */
    public static function runUntil(KernelInterface $kernel, callable $done, int $seconds = 10): void
    {
        $deadline = microtime(true) + $seconds;
        $finished = false;
        $dispatcher = $kernel->getContainer()->get('event_dispatcher');
        $stop = static function (WorkerRunningEvent $event) use ($done, $deadline, &$finished): void {
            $finished = $event->isWorkerIdle() && $done();
            if ($finished || microtime(true) > $deadline) {
                $event->getWorker()->stop();
            }
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $stop);
        try {
            self::command($kernel, 'messenger:consume', ['receivers' => ['usage'], '--sleep' => '0.02']);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $stop);
        }
        Assert::assertTrue($finished, 'The worker did not finish in time.');
    }

    /** @param array<string, mixed> $input */
    public static function command(KernelInterface $kernel, string $name, array $input = []): string
    {
        $tester = new CommandTester(new Application($kernel)->find($name));
        $tester->execute($input, ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public static function emptyQueue(): void
    {
        self::queue()->purge();
    }

    public static function waiting(): int
    {
        return self::queue()->declareQueue();
    }

    private static function queue(): \AMQPQueue
    {
        $url = $_SERVER['RABBITMQ_URL'] ?? null;
        \assert(\is_string($url));
        $parts = parse_url($url);
        \assert(\is_array($parts));
        $connection = new \AMQPConnection([
            'host' => $parts['host'] ?? '', 'port' => $parts['port'] ?? 5672,
            'login' => $parts['user'] ?? '', 'password' => $parts['pass'] ?? '',
        ]);
        $connection->connect();
        $queue = new \AMQPQueue(new \AMQPChannel($connection));
        $queue->setName('usage');
        $queue->setFlags(\AMQP_DURABLE);
        $queue->declareQueue();

        return $queue;
    }
}
