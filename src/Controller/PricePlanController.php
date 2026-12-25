<?php

declare(strict_types=1);

namespace App\Controller;

use App\Billing\Month;
use App\Billing\PricePlanRequest;
use App\Entity\PricePlan;
use App\Entity\Tenant;
use App\Http\InvalidRequest;
use App\Tenancy\TenantContext;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final readonly class PricePlanController
{
    public function __construct(private EntityManagerInterface $entityManager, private TenantContext $context)
    {
    }

    /** Only for the operator, see security.yaml. */
    #[Route('/tenants/{id}/price-plans/{month}', requirements: ['id' => '\d{1,18}'], methods: ['PUT'])]
    public function __invoke(int $id, string $month, Request $request, PricePlanRequest $reader): JsonResponse
    {
        $day = Month::parse($month);
        // So a price never changes for usage that has already happened.
        if (null === $day || $day <= Month::current()) {
            throw new InvalidRequest('The month must look like 2027-01 and must be in the future.');
        }
        $values = $reader->read($request->getContent());

        $currency = $this->context->run($id, function () use ($id, $day, $values): string {
            // Locked, or two requests for a new plan would both try to insert it.
            $tenant = $this->entityManager->find(Tenant::class, $id, LockMode::PESSIMISTIC_WRITE)
                ?? throw new NotFoundHttpException('There is no such tenant.');
            $plan = $this->entityManager->getRepository(PricePlan::class)->findOneBy(['validFrom' => $day]);
            if (null === $plan) {
                $this->entityManager->persist(new PricePlan($tenant, $day, $values['included_units'], $values['price_per_1000']));
            } else {
                $plan->change($values['included_units'], $values['price_per_1000']);
            }

            return $tenant->currency;
        });

        return new JsonResponse(['tenant_id' => $id, 'month' => $month, 'currency' => $currency] + $values);
    }
}
