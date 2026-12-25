<?php

declare(strict_types=1);

namespace App\Entity;

use Brick\Money\Money;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Never changes after it was stored. */
#[ORM\Entity]
#[ORM\Table(name: 'invoices')]
#[ORM\UniqueConstraint(columns: ['tenant_id', 'month'])]
class Invoice
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public private(set) ?int $id = null;

    /** In minor units, in the currency of the tenant. */
    #[ORM\Column(type: Types::BIGINT)]
    public private(set) int $total = 0;

    /** @var Collection<int, InvoiceLine> */
    #[ORM\OneToMany(targetEntity: InvoiceLine::class, mappedBy: 'invoice', cascade: ['persist'])]
    #[ORM\OrderBy(['usageMonth' => 'ASC'])]
    public private(set) Collection $lines;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public readonly Tenant $tenant,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $month,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
        $this->lines = new ArrayCollection();
    }

    public function add(\DateTimeImmutable $usageMonth, int $units, Money $amount): void
    {
        $line = new InvoiceLine($this, $usageMonth, $units, $amount->getMinorAmount()->toInt());
        $this->lines->add($line);
        $this->total = Money::ofMinor($this->total, $this->tenant->currency)->plus($amount)->getMinorAmount()->toInt();
    }
}
