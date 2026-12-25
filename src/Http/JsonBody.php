<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Reads the body of a request, and refuses it as a whole when one part breaks a rule. */
final readonly class JsonBody
{
    private const int MAX_BYTES = 1_000_000;
    private const int MAX_ERRORS = 20;

    public function __construct(private ValidatorInterface $validator)
    {
    }

    /** @return array<mixed> */
    public function read(string $body, Constraint $rules): array
    {
        if (\strlen($body) > self::MAX_BYTES) {
            throw new HttpException(413, 'The request is larger than 1 MB.');
        }
        try {
            $data = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The body is not valid JSON.');
        }

        $errors = [];
        foreach ($this->validator->validate($data, $rules) as $violation) {
            if (\count($errors) < self::MAX_ERRORS) {
                $errors[] = ['path' => $violation->getPropertyPath(), 'message' => (string) $violation->getMessage()];
            }
        }
        if ([] !== $errors) {
            throw new InvalidRequest('The request breaks a rule, so nothing of it was accepted.', $errors);
        }
        \assert(\is_array($data));

        return $data;
    }
}
