<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

final readonly class TenantUser implements UserInterface
{
    public function __construct(public int $tenantId)
    {
    }

    public function getRoles(): array
    {
        return ['ROLE_TENANT'];
    }

    public function getUserIdentifier(): string
    {
        return 'tenant-'.$this->tenantId;
    }

    public function eraseCredentials(): void
    {
    }
}
