<?php

declare(strict_types=1);

namespace App\Entity;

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
        public readonly int $includedUnits,
        /** In minor units, for 1,000 units: 40 cents are 0.0004 EUR per unit. */
        #[ORM\Column(name: 'price_per_1000', type: Types::BIGINT)]
        public readonly int $pricePer1000,
    ) {
    }
}
