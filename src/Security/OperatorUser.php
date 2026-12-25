<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/** Sets the prices. It is not a tenant, so it cannot read usage or invoices. */
final readonly class OperatorUser implements UserInterface
{
    public const string NAME = 'operator';

    public function getRoles(): array
    {
        return ['ROLE_OPERATOR'];
    }

    public function getUserIdentifier(): string
    {
        return self::NAME;
    }

    public function eraseCredentials(): void
    {
    }
}
