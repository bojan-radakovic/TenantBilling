<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Support\ApiTestCase;
use App\Tests\Support\Database;
use App\Tests\Support\OtherProcess;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class ReplaceApiKeyTest extends ApiTestCase
{
    public function testKeyCanBeReplacedWhileTheOldOneStillWorks(): void
    {
        $id = $this->tenant['id'];
        preg_match('/^API key: (\S+)$/m', $this->execute('create', ['tenant' => $id]), $new);
        $newKey = $new[1] ?? self::fail('No key was printed.');
        $path = "/tenants/$id/usage?month=2027-01";
        $this->call('GET', $path, 200);
        $this->call('GET', $path, 200, key: $newKey);

        $this->execute('revoke', ['tenant' => $id, 'key' => 1]);

        $this->call('GET', $path, 401);
        $this->call('GET', $path, 200, key: $newKey);
    }

    public function testLastKeyCannotBeRevoked(): void
    {
        $id = $this->tenant['id'];
        self::assertStringContainsString('only active key', $this->execute('revoke', ['tenant' => $id, 'key' => 1], 1));

        $this->execute('create', ['tenant' => $id]);
        $this->execute('revoke', ['tenant' => $id, 'key' => 1]);
        self::assertStringContainsString('no active key 1', $this->execute('revoke', ['tenant' => $id, 'key' => 1], 1));
        self::assertStringContainsString('only active key', $this->execute('revoke', ['tenant' => $id, 'key' => 2], 1));
    }

    public function testTwoCallsCannotRevokeTheLastTwoKeys(): void
    {
        $id = $this->tenant['id'];
        $this->execute('create', ['tenant' => $id]);

        $output = OtherProcess::runDuring(['app:api-key:revoke', (string) $id, '1'], static function () use ($id): void {
            Database::owner()->executeQuery('SELECT 1 FROM tenants WHERE id = ? FOR UPDATE', [$id]);
            Database::owner()->executeStatement('UPDATE api_keys SET revoked_at = now() WHERE id = 2');
        });

        self::assertStringContainsString('only active key', $output);
    }

    public function testKeyOfAnotherTenantIsNotFound(): void
    {
        $b = $this->createTenant('B');
        $this->execute('create', ['tenant' => $b['id']]);

        self::assertStringContainsString('no active key 2', $this->execute('revoke', ['tenant' => $this->tenant['id'], 'key' => 2], 1));
        $this->call('GET', "/tenants/{$b['id']}/usage?month=2027-01", 200, key: $b['apiKey']);
    }

    public function testUnknownTenantGetsNoKey(): void
    {
        self::assertStringContainsString('does not exist', $this->execute('create', ['tenant' => 999], 1));
    }

    /** @param array<string, int> $input */
    private function execute(string $command, array $input, int $exitCode = 0): string
    {
        $tester = new CommandTester(new Application(self::bootedKernel())->find('app:api-key:'.$command));
        $tester->execute($input, ['capture_stderr_separately' => true]);
        self::assertSame($exitCode, $tester->getStatusCode(), $tester->getErrorOutput());

        // The box around an error breaks its lines.
        return $tester->getDisplay().preg_replace('/\s+/', ' ', $tester->getErrorOutput());
    }
}
