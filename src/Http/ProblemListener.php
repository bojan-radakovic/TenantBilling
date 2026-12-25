<?php

declare(strict_types=1);

namespace App\Http;

use Doctrine\DBAL\Exception\ConnectionException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\TransportException;

/** After the listeners that log the error and that ask for a key, and before Symfony's own error page. */
#[AsEventListener(priority: -64)]
final class ProblemListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        $event->setResponse(match (true) {
            $e instanceof InvalidRequest => Problem::response(422, $e->getMessage(), $e->errors),
            $e instanceof HttpExceptionInterface => Problem::response(
                $e->getStatusCode(),
                $e->getMessage(),
                headers: $e->getHeaders(),
            ),
            // The caller cannot know whether the request was accepted, and can safely send it again.
            $e instanceof TransportException, $e instanceof ConnectionException => Problem::response(
                503,
                'The service is not available now. Send the same request again.',
                headers: ['Retry-After' => '5'],
            ),
            default => Problem::response(500, 'An unexpected error.'),
        });
    }
}
