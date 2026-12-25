<?php

declare(strict_types=1);

namespace App\Command;

use App\Tenancy\TenantKeys;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:api-key:create', 'Gives a tenant one more API key. The old ones still work')]
final readonly class CreateApiKeyCommand
{
    public function __construct(private TenantKeys $keys)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The id of the tenant')] int $tenant): int
    {
        try {
            $key = $this->keys->create($tenant);
        } catch (\DomainException $e) {
            $io->getErrorStyle()->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->writeln('Key:     '.$key['id']);
        $io->writeln('API key: '.$key['apiKey']);
        $io->getErrorStyle()->note('The key is not stored and cannot be shown again.');

        return Command::SUCCESS;
    }
}
