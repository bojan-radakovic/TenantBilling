<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class ApiKeyHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private Connection $connection,
        #[Autowire(env: 'OPERATOR_KEY_HASH')]
        private string $operatorKeyHash,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        // Without a hash in the environment there is no operator.
        if (hash_equals($this->operatorKeyHash, ApiKey::hash($accessToken))) {
            return new UserBadge(OperatorUser::NAME, static fn (): OperatorUser => new OperatorUser());
        }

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
