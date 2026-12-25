<?php

declare(strict_types=1);

namespace App\Command;

use App\Security\ApiKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:operator-key:create', 'Makes a key for the operator and the line for .env')]
final readonly class CreateOperatorKeyCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $key = ApiKey::generate('op_');
        $io->writeln('Operator key: '.$key);
        $io->writeln('OPERATOR_KEY_HASH='.ApiKey::hash($key));
        $io->getErrorStyle()->note('Put the second line into .env and start the service again. The key is not stored.');

        return Command::SUCCESS;
    }
}
