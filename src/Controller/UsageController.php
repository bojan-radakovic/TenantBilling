<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\InvalidRequest;
use App\Security\TenantUser;
use App\Usage\StoreUsageEvents;
use App\Usage\UsageEventStore;
use App\Usage\UsageRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final readonly class UsageController
{
    public function __construct(private UsageEventStore $store)
    {
    }

    #[Route('/usage-events', methods: ['POST'])]
    public function accept(
        Request $request,
        #[CurrentUser] TenantUser $user,
        UsageRequest $reader,
        MessageBusInterface $bus,
    ): JsonResponse {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $events = $reader->read($request->getContent(), $now, $this->store->firstDay($user->tenantId));

        // Throws if RabbitMQ does not confirm the message, so 202 means that it has it.
        $bus->dispatch(new StoreUsageEvents($user->tenantId, $now->format('Y-m-d\TH:i:s.uP'), $events));

        return new JsonResponse(['accepted' => \count($events)], 202);
    }

    #[Route('/tenants/{id}/usage', methods: ['GET'])]
    public function usage(string $id, Request $request, #[CurrentUser] TenantUser $user): JsonResponse
    {
        if ($id !== (string) $user->tenantId) {
            throw new NotFoundHttpException('There is no such tenant.');
        }
        $month = $request->query->getString('month');
        if (1 !== preg_match('~^20\d\d-(0[1-9]|1[0-2])\z~', $month)) {
            throw new InvalidRequest('The month must look like 2027-01.');
        }

        $usage = $this->store->usage($user->tenantId, new \DateTimeImmutable($month.'-01', new \DateTimeZone('UTC')));

        return new JsonResponse(['tenant_id' => $user->tenantId, 'month' => $month] + $usage);
    }
}
