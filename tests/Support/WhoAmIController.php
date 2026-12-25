<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Security\TenantUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Exists only in the tests: there is no endpoint that needs a key yet. It asks for no user itself, so only
 * the rule for all paths can refuse a request without a key.
 */
final class WhoAmIController
{
    #[Route('/test/who-am-i')]
    public function __invoke(#[CurrentUser] ?TenantUser $user): JsonResponse
    {
        return new JsonResponse(['tenant' => $user?->tenantId]);
    }
}
