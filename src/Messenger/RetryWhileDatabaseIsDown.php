<?php

declare(strict_types=1);

namespace App\Messenger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Retries without a limit while the database cannot be reached. After the last retry a message goes to the
 * failed ones, and they are stored in the same database.
 */
final readonly class RetryWhileDatabaseIsDown implements MiddlewareInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            if (null !== $envelope->last(ReceivedStamp::class) && !$this->databaseAnswers()) {
                throw new RecoverableMessageHandlingException('The database cannot be reached.', previous: $e);
            }

            throw $e;
        }
    }

    private function databaseAnswers(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1');

            return true;
        } catch (Exception) {
            return false;
        }
    }
}
