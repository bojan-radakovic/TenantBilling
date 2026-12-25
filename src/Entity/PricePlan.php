<?php

declare(strict_types=1);

namespace App\Entity;

use Brick\Math\RoundingMode;
use Brick\Money\Context\DefaultContext;
use Brick\Money\Money;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'price_plans')]
#[ORM\UniqueConstraint(columns: ['tenant_id', 'valid_from'])]
class PricePlan
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public readonly Tenant $tenant,
        /** The first day of the first month in which the plan is valid. */
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $validFrom,
        #[ORM\Column(type: Types::BIGINT)]
        public private(set) int $includedUnits,
        /** In minor units, for 1,000 units: 40 cents are 0.0004 EUR per unit. */
        #[ORM\Column(name: 'price_per_1000', type: Types::BIGINT)]
        public private(set) int $pricePer1000,
    ) {
    }

    public function change(int $includedUnits, int $pricePer1000): void
    {
        $this->includedUnits = $includedUnits;
        $this->pricePer1000 = $pricePer1000;
    }

    /** What the usage of one whole month costs, rounded once. */
    public function charge(int $units): Money
    {
        return Money::ofMinor($this->pricePer1000, $this->tenant->currency)
            ->toRational()
            ->multipliedBy(max(0, $units - $this->includedUnits))
            ->dividedBy(1000)
            ->toContext(new DefaultContext(), RoundingMode::HalfUp);
    }
}
