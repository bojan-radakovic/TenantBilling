<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One change of a price plan. It can only be added. */
#[ORM\Entity]
#[ORM\Table(name: 'price_audit')]
class PriceAudit
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public private(set) ?int $id = null;

    /**
     * @param array<string, mixed>|null $oldValue null when the plan is new
     * @param array<string, mixed>      $newValue
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public readonly Tenant $tenant,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $actor,
        #[ORM\Column(type: Types::JSON, nullable: true)]
        public readonly ?array $oldValue,
        #[ORM\Column(type: Types::JSON)]
        public readonly array $newValue,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
