<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;

final class OtherProcess
{
    /**
     * Starts a command while a transaction with the given work is open, and commits when the command waits for it.
     *
     * @param list<string>     $command name and arguments
     * @param callable(): void $work
     */
    public static function runDuring(array $command, callable $work): string
    {
        $owner = Database::owner();
        $owner->beginTransaction();
        $work();
        $log = (string) tempnam(sys_get_temp_dir(), 'process');
        $process = proc_open(
            [\PHP_BINARY, 'bin/console', ...$command],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            \dirname(__DIR__, 2),
        );
        Assert::assertIsResource($process);
        $waits = false;
        for ($i = 0; $i < 500 && !$waits; ++$i) {
            usleep(20_000);
            $waits = 0 < $owner->fetchOne('SELECT count(*) FROM pg_locks WHERE NOT granted');
        }
        $owner->commit();
        proc_close($process);
        $output = (string) file_get_contents($log);
        Assert::assertTrue($waits, 'The command did not wait: '.$output);

        return $output;
    }
}
