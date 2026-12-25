<?php

declare(strict_types=1);

namespace App\Tests;

use App\Security\ApiKey;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantCreator;
use App\Tests\Support\Database;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiKeyTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        Database::clean();
        $this->client = self::createClient();
    }

    public function testKeyBelongsToItsTenant(): void
    {
        $creator = self::getContainer()->get(TenantCreator::class);
        $a = $creator->create('A', 'EUR', 0, 0);
        $b = $creator->create('B', 'EUR', 0, 0);

        foreach ([$a, $b] as $tenant) {
            $this->client->request('GET', '/test/who-am-i', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tenant['apiKey']]);
            self::assertResponseIsSuccessful();
            self::assertSame(json_encode(['tenant' => $tenant['id']]), $this->client->getResponse()->getContent());
        }
    }

    /** @param array<string, string> $headers */
    #[DataProvider('badKeys')]
    public function testBadKeyIsRefused(array $headers): void
    {
        self::getContainer()->get(TenantCreator::class)->create('A', 'EUR', 0, 0);

        $this->client->request('GET', '/test/who-am-i', server: $headers);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function badKeys(): iterable
    {
        yield 'no key' => [[]];
        yield 'unknown key' => [['HTTP_AUTHORIZATION' => 'Bearer tb_'.str_repeat('0', 64)]];
        yield 'empty key' => [['HTTP_AUTHORIZATION' => 'Bearer ']];
        yield 'other scheme' => [['HTTP_AUTHORIZATION' => 'Basic YTpi']];
    }

    public function testStoredHashIsNotKey(): void
    {
        self::getContainer()->get(TenantCreator::class)->create('A', 'EUR', 0, 0);
        $hash = Database::owner()->fetchOne('SELECT api_key_hash FROM tenants');
        self::assertIsString($hash);

        $this->client->request('GET', '/test/who-am-i', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$hash]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testServiceCannotReadTheKeysOfOtherTenants(): void
    {
        $creator = self::getContainer()->get(TenantCreator::class);
        $a = $creator->create('A', 'EUR', 0, 0);
        $creator->create('B', 'EUR', 0, 0);

        self::assertSame(2, Database::owner()->fetchOne('SELECT count(*) FROM api_keys'));
        self::assertSame([ApiKey::hash($a['apiKey'])], self::getContainer()->get(TenantContext::class)->run(
            $a['id'],
            static fn (): array => self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT key_hash FROM api_keys'),
        ));
    }

    public function testHealthNeedsNoKey(): void
    {
        $this->client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertSame('{"status":"ok"}', $this->client->getResponse()->getContent());
    }
}
