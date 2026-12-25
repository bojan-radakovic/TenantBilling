<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class ApiKeyHandler implements AccessTokenHandlerInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM tenants WHERE api_key_hash = ?',
            [ApiKey::hash($accessToken)],
        );
        if (!\is_int($id)) {
            throw new BadCredentialsException();
        }

        return new UserBadge((string) $id, static fn (): TenantUser => new TenantUser($id));
    }
}
