<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class InvalidRequest extends HttpException
{
    /** @param list<array{path: string, message: string}> $errors */
    public function __construct(string $message, public readonly array $errors = [])
    {
        parent::__construct(422, $message);
    }
}
