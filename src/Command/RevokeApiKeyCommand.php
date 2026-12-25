<?php

declare(strict_types=1);

namespace App\Command;

use App\Tenancy\TenantKeys;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:api-key:revoke', 'Ends an API key of a tenant, but never its last one')]
final readonly class RevokeApiKeyCommand
{
    public function __construct(private TenantKeys $keys)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The id of the tenant')] int $tenant,
        #[Argument('The id of the key, not the key itself')] int $key,
    ): int {
        try {
            $this->keys->revoke($tenant, $key);
        } catch (\DomainException $e) {
            $io->getErrorStyle()->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->writeln(\sprintf('Key %d does not work any more.', $key));

        return Command::SUCCESS;
    }
}
