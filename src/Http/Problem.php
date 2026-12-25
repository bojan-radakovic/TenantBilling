<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** An error as application/problem+json (RFC 9457). */
final class Problem
{
    /**
     * @param list<array{path: string, message: string}> $errors
     * @param array<array-key, mixed>                    $headers
     */
    public static function response(int $status, string $detail, array $errors = [], array $headers = []): JsonResponse
    {
        $problem = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
        ];
        if ([] !== $errors) {
            $problem['errors'] = $errors;
        }

        return new JsonResponse($problem, $status, ['Content-Type' => 'application/problem+json'] + $headers);
    }
}
