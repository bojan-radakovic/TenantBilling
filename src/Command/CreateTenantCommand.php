<?php

declare(strict_types=1);

namespace App\Command;

use App\Billing\PricePlanRequest;
use App\Tenancy\TenantCreator;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:tenant:create', 'Creates a tenant with its first price plan and shows its API key once')]
final readonly class CreateTenantCommand
{
    private const array CURRENCIES = ['EUR', 'USD'];

    public function __construct(private TenantCreator $tenants)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The name of the tenant')] string $name,
        #[Option('EUR or USD. It cannot be changed later')] string $currency = 'EUR',
        #[Option('Units per month without a charge')] int $includedUnits = 0,
        #[Option('Price of 1,000 further units, in minor units (cents)', 'price-per-1000')] int $pricePer1000 = 0,
    ): int {
        $error = match (true) {
            '' === trim($name) => 'The name is empty.',
            !\in_array($currency, self::CURRENCIES, true) => 'The currency must be EUR or USD.',
            $includedUnits < 0 || $includedUnits > PricePlanRequest::MAX_UNITS => 'The included units must be from 0 to 1,000,000,000,000.',
            $pricePer1000 < 0 || $pricePer1000 > PricePlanRequest::MAX_PRICE => 'The price must be from 0 to 1,000,000,000.',
            default => null,
        };
        if (null !== $error) {
            $io->getErrorStyle()->error($error);

            return Command::INVALID;
        }

        $tenant = $this->tenants->create($name, $currency, $includedUnits, $pricePer1000);
        $io->writeln('Tenant:  '.$tenant['id']);
        $io->writeln('API key: '.$tenant['apiKey']);
        $io->getErrorStyle()->note('The key is not stored and cannot be shown again.');

        return Command::SUCCESS;
    }
}
