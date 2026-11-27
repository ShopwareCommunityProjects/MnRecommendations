<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs against a real Shopware installation with the plugin active.
 * Tests clean up the data they create.
 *
 *   MN_RECOMMENDATIONS_SALES_CHANNEL_ID  storefront sales channel to test with (required)
 *   MN_RECOMMENDATIONS_CUSTOMER_ID       a customer of that channel (optional)
 *   APP_ENV                              defaults to prod
 *
 * tests/ci/seed.php prints these variables.
 */
abstract class IntegrationTestCase extends TestCase
{
    private static ?KernelInterface $kernel = null;

    /**
     * @var array{id: string, accessKey: string, secret: string}|null
     */
    private static ?array $integration = null;

    private static ?string $adminToken = null;

    /**
     * Every test starts like a new request: services_resetter resets the services tagged
     * kernel.reset, as the kernel does between requests (among them the plugin's per-request
     * OpenSearch failure breaker, which would otherwise leak from one test class into the next).
     * In setUp() rather than tearDown(): every subclass calls parent::setUp(), not every
     * tearDown() override calls its parent. After the sales-channel check, so a run without the
     * seed variables skips without booting the kernel.
     */
    protected function setUp(): void
    {
        static::salesChannelId();
        $resetter = static::container()->get('services_resetter');
        static::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$integration !== null) {
            static::connection()->executeStatement('DELETE FROM `integration` WHERE id = :id', ['id' => Uuid::fromHexToBytes(self::$integration['id'])]);
            self::$integration = null;
            self::$adminToken = null;
        }
    }

    protected static function salesChannelId(): string
    {
        $id = getenv('MN_RECOMMENDATIONS_SALES_CHANNEL_ID');
        if (!\is_string($id) || $id === '') {
            static::markTestSkipped('Set MN_RECOMMENDATIONS_SALES_CHANNEL_ID to run the integration tests (see tests/ci/seed.php).');
        }

        return $id;
    }

    protected static function customerId(): string
    {
        $id = getenv('MN_RECOMMENDATIONS_CUSTOMER_ID');
        if (!\is_string($id) || $id === '') {
            static::markTestSkipped('Set MN_RECOMMENDATIONS_CUSTOMER_ID to run this test (see tests/ci/seed.php).');
        }

        return $id;
    }

    /**
     * A service from the container, typed.
     *
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    protected static function service(string $id): object
    {
        $service = static::container()->get($id);
        \assert($service instanceof $id);

        return $service;
    }

    /**
     * @return EntityRepository<EntityCollection<\Shopware\Core\Framework\DataAbstractionLayer\Entity>>
     */
    protected static function repository(string $entityName): EntityRepository
    {
        $repository = static::container()->get($entityName . '.repository');
        \assert($repository instanceof EntityRepository);

        return $repository;
    }

    protected static function connection(): Connection
    {
        return static::service(Connection::class);
    }

    protected static function container(): ContainerInterface
    {
        return static::kernel()->getContainer();
    }

    protected static function kernel(): KernelInterface
    {
        if (self::$kernel === null) {
            $shopwareDir = getenv('SHOPWARE_DIR') ?: \dirname(__DIR__, 5);
            // a Shopware checkout in CI has no .env: the variables come from the environment
            if (is_file($shopwareDir . '/.env') || is_file($shopwareDir . '/.env.dist')) {
                (new Dotenv())->usePutenv()->bootEnv($shopwareDir . '/.env');
            }
            $classLoader = require $shopwareDir . '/vendor/autoload.php';
            $kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
            \assert($kernel instanceof KernelInterface);
            self::$kernel = $kernel;
            self::$kernel->boot();
        }

        return self::$kernel;
    }

    protected static function adminContext(): Context
    {
        return Context::createDefaultContext();
    }

    protected function salesChannelContext(?string $customerId = null, ?string $salesChannelId = null): SalesChannelContext
    {
        $options = $customerId !== null ? ['customerId' => $customerId] : [];

        return static::service(SalesChannelContextFactory::class)->create(Uuid::randomHex(), $salesChannelId ?? static::salesChannelId(), $options);
    }

    /**
     * A request to the Admin API through the kernel (no web server needed),
     * authenticated as a temporary admin integration that is removed after the test class.
     *
     * @param array<string, mixed>|null $body JSON body
     * @param array<string, string> $headers extra headers, e.g. ['sw-language-id' => ...]
     */
    protected static function adminApi(string $method, string $uri, ?array $body = null, array $headers = []): Response
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . self::adminToken(), 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return static::kernel()->handle(Request::create($uri, $method, [], [], [], $server, $body === null ? null : json_encode($body, \JSON_THROW_ON_ERROR)));
    }

    /**
     * The decoded JSON body of a response, failing the test on another status.
     *
     * @return array<string, mixed>
     */
    protected static function json(Response $response, int $expectedStatus = 200): array
    {
        $content = (string) $response->getContent();
        static::assertSame($expectedStatus, $response->getStatusCode(), $content);
        if ($content === '') {
            return [];
        }
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private static function adminToken(): string
    {
        if (self::$adminToken !== null) {
            return self::$adminToken;
        }

        if (self::$integration === null) {
            $integration = ['id' => Uuid::randomHex(), 'accessKey' => 'SWIA' . strtoupper(bin2hex(random_bytes(12))), 'secret' => bin2hex(random_bytes(24))];
            static::repository('integration')->create([[
                'id' => $integration['id'],
                'label' => 'MnRecommendations integration tests',
                'accessKey' => $integration['accessKey'],
                'secretAccessKey' => $integration['secret'],
                'admin' => true,
            ]], static::adminContext());
            self::$integration = $integration;
        }

        $response = static::kernel()->handle(Request::create('/api/oauth/token', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'grant_type' => 'client_credentials',
            'client_id' => self::$integration['accessKey'],
            'client_secret' => self::$integration['secret'],
        ], \JSON_THROW_ON_ERROR)));
        $token = static::json($response)['access_token'] ?? null;
        static::assertIsString($token);

        return self::$adminToken = $token;
    }
}
