<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tenancy\TenantCreator;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

abstract class ApiTestCase extends WebTestCase
{
    /** Its hash is in docker-compose.yml. */
    protected const string OPERATOR = 'test';

    protected KernelBrowser $client;
    /** @var array{id: int, apiKey: string} */
    protected array $tenant;

    protected function setUp(): void
    {
        Database::clean();
        $this->client = self::createClient();
        Worker::emptyQueue();
        $this->tenant = $this->createTenant('A');
    }

    /**
     * With a price since four months ago, so the tests do not depend on the day of the month.
     *
     * @return array{id: int, apiKey: string}
     */
    protected function createTenant(string $name, int $includedUnits = 0, int $pricePer1000 = 0): array
    {
        $tenant = self::getContainer()->get(TenantCreator::class)->create($name, 'EUR', $includedUnits, $pricePer1000);
        Database::owner()->executeStatement(
            "UPDATE price_plans SET valid_from = valid_from - interval '4 months' WHERE tenant_id = ?",
            [$tenant['id']],
        );
        Database::owner()->executeStatement(
            "UPDATE tenants SET closed_through = closed_through - interval '4 months' WHERE id = ?",
            [$tenant['id']],
        );

        return $tenant;
    }

    protected static function bootedKernel(): KernelInterface
    {
        \assert(null !== self::$kernel);

        return self::$kernel;
    }

    /**
     * Sends a request and checks the answer against openapi.yaml.
     *
     * @return array<mixed>
     */
    protected function call(string $method, string $path, int $status, ?string $body = null, ?string $key = null): array
    {
        $this->client->request($method, $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.($key ?? $this->tenant['apiKey']),
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);
        $response = $this->client->getResponse();
        $content = (string) $response->getContent();
        self::assertSame($status, $response->getStatusCode(), $content);

        $template = (string) preg_replace(
            ['~^/(tenants|invoices)/[^/]+~', '~/price-plans/.+~'],
            ['/$1/{id}', '/price-plans/{month}'],
            (string) parse_url($path, \PHP_URL_PATH),
        );
        $factory = new Psr17Factory();
        new ValidatorBuilder()->fromYamlFile(\dirname(__DIR__, 2).'/openapi.yaml')->getResponseValidator()->validate(
            new OperationAddress($template, strtolower($method)),
            new PsrHttpFactory($factory, $factory, $factory, $factory)->createResponse($response),
        );
        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @param list<mixed> $events */
    protected function send(array $events, int $status = 202): void
    {
        $this->call('POST', '/usage-events', $status, json_encode(['events' => $events], \JSON_THROW_ON_ERROR));
    }

    /** @return array{event_id: string, occurred_at: string, quantity: int} */
    protected static function event(string $id, int $quantity = 1, string $when = '-1 minute'): array
    {
        return ['event_id' => $id, 'occurred_at' => new \DateTimeImmutable($when)->format('Y-m-d\TH:i:s\Z'), 'quantity' => $quantity];
    }
}
