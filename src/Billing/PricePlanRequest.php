<?php

declare(strict_types=1);

namespace App\Billing;

use App\Http\JsonBody;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;

/** Reads the body of PUT /tenants/{id}/price-plans/{month}. */
final readonly class PricePlanRequest
{
    public const int MAX_UNITS = 1_000_000_000_000;
    public const int MAX_PRICE = 1_000_000_000;

    public function __construct(private JsonBody $body)
    {
    }

    /** @return array{included_units: int, price_per_1000: int} */
    public function read(string $body): array
    {
        /** @var array{included_units: int, price_per_1000: int} $plan */
        $plan = $this->body->read($body, new Assert\Sequentially([
            new Assert\NotNull(),
            new Assert\Type('array', 'This must be an object.'),
            new Assert\Collection([
                'included_units' => self::integer(self::MAX_UNITS),
                'price_per_1000' => self::integer(self::MAX_PRICE),
            ]),
        ]));

        return $plan;
    }

    private static function integer(int $max): Constraint
    {
        return new Assert\Sequentially([new Assert\NotNull(), new Assert\Type('int'), new Assert\Range(min: 0, max: $max)]);
    }
}
