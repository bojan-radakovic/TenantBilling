<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** The usage of one month: the month of the invoice, or an earlier one with events that came late. */
#[ORM\Entity]
#[ORM\Table(name: 'invoice_lines')]
#[ORM\UniqueConstraint(columns: ['tenant_id', 'invoice_id', 'usage_month'])]
class InvoiceLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public readonly Tenant $tenant;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'lines')]
        #[ORM\JoinColumn(nullable: false)]
        public readonly Invoice $invoice,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $usageMonth,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly int $units,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly int $amount,
    ) {
        $this->tenant = $invoice->tenant;
    }
}
