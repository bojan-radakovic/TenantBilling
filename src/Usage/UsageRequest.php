<?php

declare(strict_types=1);

namespace App\Usage;

use App\Http\InvalidRequest;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Reads the body of POST /usage-events. One wrong event refuses the whole request. */
final readonly class UsageRequest
{
    private const int MAX_BYTES = 1_000_000;
    private const int MAX_ERRORS = 20;
    private const string TIME = '~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d{1,6})?(Z|[+-]\d\d:\d\d)\z~';

    public function __construct(private ValidatorInterface $validator)
    {
    }

    /**
     * @param \DateTimeImmutable $firstDay the first day that has a price
     *
     * @return non-empty-list<array{event_id: string, occurred_at: string, quantity: int}>
     */
    public function read(string $body, \DateTimeImmutable $now, \DateTimeImmutable $firstDay): array
    {
        if (\strlen($body) > self::MAX_BYTES) {
            throw new HttpException(413, 'The request is larger than 1 MB.');
        }
        try {
            $data = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The body is not valid JSON.');
        }

        $violations = $this->validator->validate($data, $this->rules($now, $firstDay));
        $errors = [];
        foreach ($violations as $violation) {
            if (\count($errors) < self::MAX_ERRORS) {
                $errors[] = ['path' => $violation->getPropertyPath(), 'message' => (string) $violation->getMessage()];
            }
        }
        if ([] !== $errors) {
            throw new InvalidRequest('No event of this request was accepted.', $errors);
        }

        \assert(\is_array($data));
        /** @var non-empty-list<array{event_id: string, occurred_at: string, quantity: int}> $events */
        $events = $data['events'];

        return $events;
    }

    /**
     * NotNull is everywhere, because the other rules accept null.
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private function rules(\DateTimeImmutable $now, \DateTimeImmutable $firstDay): array
    {
        $earliest = max($now->modify('-90 days'), $firstDay);
        $latest = $now->modify('+5 minutes');

        return [
            new Assert\Sequentially([
                new Assert\NotNull(),
                new Assert\Type('array', 'This must be an object.'),
                new Assert\Collection(['events' => new Assert\Sequentially([
                    new Assert\NotNull(),
                    new Assert\Type('list', 'This must be a list.'),
                    new Assert\Count(min: 1, max: 1000),
                    new Assert\All(new Assert\Sequentially([
                        new Assert\NotNull(),
                        new Assert\Type('array', 'This must be an object.'),
                        new Assert\Collection([
                            'event_id' => new Assert\Sequentially([
                                new Assert\NotNull(),
                                new Assert\Type('string'),
                                new Assert\NotBlank(), // Regex accepts an empty text
                                new Assert\Regex('~^[\x21-\x7E]{1,100}\z~', 'This must be 1 to 100 visible ASCII characters.'),
                            ]),
                            'occurred_at' => new Assert\Sequentially([
                                new Assert\NotNull(),
                                new Assert\Type('string'),
                                new Assert\Callback(static fn (string $time, ExecutionContextInterface $context) => self::checkTime($time, $earliest, $latest, $context)),
                            ]),
                            'quantity' => new Assert\Sequentially([
                                new Assert\NotNull(),
                                new Assert\Type('int'),
                                new Assert\Range(min: 1, max: 1_000_000_000),
                            ]),
                        ]),
                    ])),
                ])]),
            ]),
        ];
    }

    private static function checkTime(
        string $time,
        \DateTimeImmutable $earliest,
        \DateTimeImmutable $latest,
        ExecutionContextInterface $context,
    ): void {
        try {
            $instant = 1 === preg_match(self::TIME, $time) ? new \DateTimeImmutable($time) : null;
        } catch (\DateMalformedStringException) {
            $instant = null;
        }
        // PHP accepts 30 February and makes it 2 March, but with a warning.
        if (null === $instant || false !== \DateTimeImmutable::getLastErrors()) {
            $context->addViolation('This must be a time with an offset, such as 2027-01-31T12:00:00Z.');

            return;
        }
        if ($instant < $earliest || $instant > $latest) {
            $context->addViolation(\sprintf(
                'This must be between %s and 5 minutes from now.',
                $earliest->format(\DateTimeInterface::RFC3339),
            ));
        }
    }
}
