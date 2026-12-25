<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Security\TenantUser;
use App\Tenancy\TenantContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class InvoiceController
{
    public function __construct(private EntityManagerInterface $entityManager, private TenantContext $context)
    {
    }

    #[Route('/tenants/{id}/invoices', methods: ['GET'])]
    public function list(string $id, #[CurrentUser] TenantUser $user): JsonResponse
    {
        if ($id !== (string) $user->tenantId) {
            throw new NotFoundHttpException('There is no such tenant.');
        }

        return new JsonResponse(['invoices' => $this->context->run($user->tenantId, fn (): array => array_map(
            self::summary(...),
            $this->entityManager->getRepository(Invoice::class)->findBy([], ['month' => 'DESC']),
        ))]);
    }

    #[Route('/invoices/{id}', requirements: ['id' => '\d{1,18}'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] TenantUser $user): JsonResponse
    {
        // The database hides the invoices of others, so they look like invoices that do not exist.
        return new JsonResponse($this->context->run($user->tenantId, function () use ($id): array {
            $invoice = $this->entityManager->find(Invoice::class, $id)
                ?? throw new NotFoundHttpException('There is no such invoice.');

            return self::summary($invoice) + ['lines' => array_map(static fn (InvoiceLine $line): array => [
                'usage_month' => $line->usageMonth->format('Y-m'),
                'units' => $line->units,
                'amount' => $line->amount,
            ], $invoice->lines->getValues())];
        }));
    }

    /** @return array<string, int|string|null> */
    private static function summary(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'month' => $invoice->month->format('Y-m'),
            'currency' => $invoice->tenant->currency,
            'total' => $invoice->total,
        ];
    }
}
