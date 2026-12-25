<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'tenants')]
class Tenant
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::BIGINT)]
        public readonly int $id,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $name,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $currency,
        #[ORM\Column(type: Types::TEXT, unique: true)]
        public readonly string $apiKeyHash,
        /** The last month that was closed, as its first day. */
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $closedThrough,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
