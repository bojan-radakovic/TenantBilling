<?php

declare(strict_types=1);

namespace App\Command;

use App\Billing\Month;
use App\Billing\MonthCloser;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:invoices:close-month', 'Closes a month and makes one invoice per tenant. Safe to run again')]
final readonly class CloseMonthCommand
{
    public function __construct(private MonthCloser $closer, private LoggerInterface $logger)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('A month that has ended, such as 2027-01')] string $month): int
    {
        $day = Month::parse($month);
        if (null === $day || $day >= Month::current()) {
            $io->getErrorStyle()->error('The month must look like 2027-01 and must have ended.');

            return Command::INVALID;
        }

        $made = $failed = 0;
        foreach ($this->closer->openTenants($day) as $tenant) {
            try {
                $made += (int) $this->closer->close($tenant, $day);
            } catch (\Throwable $e) {
                // The others get their invoices, and the next run tries this one again.
                ++$failed;
                $this->logger->error('Tenant {tenant} has no invoice for {month}.', ['tenant' => $tenant, 'month' => $month, 'exception' => $e]);
                $io->getErrorStyle()->writeln(\sprintf('Tenant %d failed: %s', $tenant, $e->getMessage()));
            }
        }
        $io->writeln(\sprintf('%d invoices made, %d tenants failed.', $made, $failed));

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
