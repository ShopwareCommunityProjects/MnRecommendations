<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A storefront "browser" for the cross-cutting tests: in-process requests with
 * a mock session and the cookies the responses set, fresh services before
 * each request (as in production), and placement settings that are kept aside
 * and restored. Customers, carts and contexts the tests create are removed in
 * tearDown; other data goes through create() (deleted by the parent).
 */
abstract class CrossCuttingTestCase extends StorefrontTestCase
{
    protected const CUSTOMER_PASSWORD = 'shopware-ci-t14';

    /** @var array<string, string> */
    protected array $cookies = [];

    private ?Session $session = null;

    private ?SalesChannelContext $lastContext = null;

    /** @var list<Session> every session used, their carts are deleted */
    private array $sessions = [];

    /** @var list<string> customers created by the test */
    private array $customers = [];

    /** @var list<array<string, mixed>>|null placement setting rows kept aside */
    private ?array $keptPlacementRows = null;

    /** @var list<array{string, string}> placement and sales channel of the rows kept aside */
    private array $keptPlacementKeys = [];

    protected function tearDown(): void
    {
        try {
            $this->removeSessionsAndCustomers();
        } finally {
            try {
                $this->restorePlacementSettings();
            } finally {
                parent::tearDown();
            }
        }
    }

    protected static function secondSalesChannelId(): string
    {
        return self::env('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID', 'tests/ci/seed/auto-recently-viewed.php');
    }

    protected static function env(string $name, string $seedFile): string
    {
        $value = getenv($name);
        if (!\is_string($value) || $value === '') {
            static::markTestSkipped('Set ' . $name . ' (see ' . $seedFile . ').');
        }

        return $value;
    }

    /**
     * The sales channel context Shopware resolved for the browser's last
     * request (customer, rules, language and currency as in production).
     */
    protected function lastSalesChannelContext(): SalesChannelContext
    {
        static::assertNotNull($this->lastContext, 'a storefront request ran');

        return $this->lastContext;
    }

    protected function newBrowser(): void
    {
        $this->session = null;
        $this->lastContext = null;
        $this->cookies = [];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function request(string $method, string $url, array $parameters = [], bool $xhr = false): Response
    {
        // fresh services per request, as in production: kernel->handle() doesn't reset them
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();

        $request = Request::create($url, $method, $parameters, $this->cookies, [], $xhr ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        if ($this->session === null) {
            $this->session = new Session(new MockArraySessionStorage());
            $this->sessions[] = $this->session;
        }
        $request->setSession($this->session);

        // the HTTP cache layer handles a copy of the request: take the context from the response event
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $capture = function (ResponseEvent $event): void {
            $context = $event->getRequest()->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
            if ($event->isMainRequest() && $context instanceof SalesChannelContext) {
                $this->lastContext = $context;
            }
        };
        $dispatcher->addListener(KernelEvents::RESPONSE, $capture);
        try {
            $response = static::kernel()->handle($request);
        } finally {
            $dispatcher->removeListener(KernelEvents::RESPONSE, $capture);
        }

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    /**
     * A full page as HTML, following redirects.
     */
    protected function page(string $url): string
    {
        $response = $this->request('GET', $url);
        for ($i = 0; $i < 3 && $response->isRedirection(); ++$i) {
            $location = (string) $response->headers->get('Location');
            $response = $this->request('GET', str_starts_with($location, 'http') ? $location : self::origin($url) . $location);
        }
        static::assertSame(200, $response->getStatusCode(), $url . ': ' . substr(strip_tags((string) $response->getContent()), 0, 500));

        return (string) $response->getContent();
    }

    /**
     * The product ids a placement shows in the HTML, in their order.
     *
     * @return list<string>
     */
    protected static function shownProducts(string $html, string $placement): array
    {
        preg_match_all(
            '/data-mn-recommendation-placement="' . preg_quote($placement, '/') . '"[^>]*data-mn-recommendation-product="([0-9a-f]{32})"/',
            $html,
            $matches,
        );

        return $matches[1];
    }

    /**
     * Follows the widget placeholder of a placement in the HTML (what the
     * storefront JS does) and returns the widget's HTML; '' for 204.
     */
    protected function followPlaceholder(string $html, string $placement, string $baseUrl): string
    {
        $found = preg_match(
            '/<div class="mn-recommendations-placeholder"[^>]*data-mn-recommendation-widget-options="([^"]+)"[^>]*data-mn-recommendation-placement="' . preg_quote($placement, '/') . '"/',
            $html,
            $match,
        );
        static::assertSame(1, $found, 'a widget placeholder for ' . $placement);
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($options);
        static::assertIsString($options['url'] ?? null);
        $path = (string) $options['url'];

        $response = $this->request('GET', str_starts_with($path, 'http') ? $path : self::origin($baseUrl) . $path, xhr: true);
        if ($response->getStatusCode() === Response::HTTP_NO_CONTENT) {
            return '';
        }
        static::assertSame(200, $response->getStatusCode(), substr((string) $response->getContent(), 0, 500));

        return (string) $response->getContent();
    }

    protected function login(string $email, ?string $baseUrl = null): void
    {
        $response = $this->request('POST', ($baseUrl ?? static::storefrontUrl()) . '/account/login', ['username' => $email, 'password' => self::CUSTOMER_PASSWORD]);
        static::assertLessThan(400, $response->getStatusCode());
        static::assertContains('logged-in', explode(',', $this->cookies['sw-states'] ?? ''), 'the customer is logged in');
    }

    protected function addToCart(string $productId, ?string $baseUrl = null): void
    {
        $response = $this->request('POST', ($baseUrl ?? static::storefrontUrl()) . '/checkout/line-item/add', [
            'redirectTo' => 'frontend.checkout.cart.page',
            'lineItems' => [$productId => ['id' => $productId, 'referencedId' => $productId, 'type' => 'product', 'quantity' => 1]],
        ], xhr: true);
        static::assertLessThan(400, $response->getStatusCode());
    }

    /**
     * A customer of the sales channel (default: the base channel), deleted after the test.
     *
     * @return array{id: string, email: string}
     */
    protected function createCustomer(?string $customerGroupId = null, ?string $salesChannelId = null): array
    {
        $salesChannelId ??= static::salesChannelId();
        $channel = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($salesChannelId)],
        );
        static::assertIsArray($channel);
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        static::assertIsString($salutationId);
        // older 6.7 releases still require a default payment method on the customer (as tests/ci/seed.php)
        $payment = static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null
            ? ['defaultPaymentMethodId' => static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1')]
            : [];

        $id = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $email = 'mn-recommendations-t14-' . $id . '@example.com';
        static::repository('customer')->create([[
            'id' => $id,
            'salesChannelId' => $salesChannelId,
            'groupId' => $customerGroupId ?? $channel['customer_group_id'],
            'customerNumber' => 'MN-REC-T14-' . $id,
            'salutationId' => $salutationId,
            'firstName' => 'Cross',
            'lastName' => 'Cutting',
            'email' => $email,
            'password' => self::CUSTOMER_PASSWORD,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [[
                'id' => $addressId,
                'salutationId' => $salutationId,
                'firstName' => 'Cross',
                'lastName' => 'Cutting',
                'street' => 'Teststraße 1',
                'zipcode' => '10115',
                'city' => 'Berlin',
                'countryId' => $channel['country_id'],
            ]],
            ...$payment,
        ]], static::adminContext());
        $this->customers[] = $id;

        return ['id' => $id, 'email' => $email];
    }

    /**
     * Keeps the current rows of the placements in the channels aside (restored
     * after the test), so the test starts with all of them off.
     *
     * @param list<string> $placements
     * @param list<string> $salesChannelIds
     */
    protected function keepPlacementSettings(array $placements, array $salesChannelIds): void
    {
        $this->keptPlacementRows ??= [];
        foreach ($placements as $placement) {
            foreach ($salesChannelIds as $salesChannelId) {
                $this->keptPlacementKeys[] = [$placement, $salesChannelId];
                $rows = static::connection()->fetchAllAssociative(
                    'SELECT * FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
                    ['placement' => $placement, 'channel' => Uuid::fromHexToBytes($salesChannelId)],
                );
                array_push($this->keptPlacementRows, ...$rows);
            }
        }
        $this->deletePlacementSettings();
    }

    protected function setPlacement(string $placement, string $salesChannelId, ?string $setupId, bool $active = true): void
    {
        $existing = static::connection()->fetchOne(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => $placement, 'channel' => Uuid::fromHexToBytes($salesChannelId)],
        );
        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => \is_string($existing) ? $existing : Uuid::randomHex(),
            'placement' => $placement,
            'salesChannelId' => $salesChannelId,
            'setupId' => $setupId,
            'active' => $active,
        ]], static::adminContext());
    }

    /**
     * A product_detail layout with one mn-recommendations element showing the setup.
     */
    protected function createProductLayout(string $setupId): string
    {
        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC T14 layout',
            'sections' => [[
                'type' => 'default',
                'position' => 0,
                'sizingMode' => 'boxed',
                'blocks' => [[
                    'type' => 'mn-recommendations',
                    'position' => 0,
                    'sectionPosition' => 'main',
                    'slots' => [[
                        'type' => RecommendationsCmsElementResolver::TYPE,
                        'slot' => 'recommendations',
                        'config' => [
                            'source' => ['source' => 'static', 'value' => 'fixed'],
                            'setupId' => ['source' => 'static', 'value' => $setupId],
                        ],
                    ]],
                ]],
            ]],
        ]);
    }

    protected static function origin(string $url): string
    {
        $parts = parse_url($url);
        static::assertIsArray($parts);

        return ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    protected static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function removeSessionsAndCustomers(): void
    {
        $tokens = array_values(array_filter(array_map(static fn (Session $session): mixed => $session->get('sw-context-token'), $this->sessions), 'is_string'));
        if ($tokens !== []) {
            static::connection()->executeStatement('DELETE FROM cart WHERE token IN (:tokens)', ['tokens' => $tokens], ['tokens' => \Doctrine\DBAL\ArrayParameterType::STRING]);
            static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE token IN (:tokens)', ['tokens' => $tokens], ['tokens' => \Doctrine\DBAL\ArrayParameterType::STRING]);
        }
        $this->sessions = [];
        $this->newBrowser();

        foreach ($this->customers as $customerId) {
            $customer = ['id' => Uuid::fromHexToBytes($customerId)];
            static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', $customer);
            static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = :id', $customer);
            static::repository('customer')->delete([['id' => $customerId]], static::adminContext());
        }
        $this->customers = [];
    }

    private function deletePlacementSettings(): void
    {
        foreach ($this->keptPlacementKeys as [$placement, $salesChannelId]) {
            $ids = static::connection()->fetchFirstColumn(
                'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
                ['placement' => $placement, 'channel' => Uuid::fromHexToBytes($salesChannelId)],
            );
            if ($ids !== []) {
                // through the DAL, so cached pages are invalidated
                static::repository('mn_recommendation_placement_setting')->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $ids), static::adminContext());
            }
        }
    }

    private function restorePlacementSettings(): void
    {
        $rows = $this->keptPlacementRows;
        if ($rows === null) {
            return;
        }
        $this->deletePlacementSettings();
        foreach ($rows as $row) {
            $setupId = $row['setup_id'] ?? null;
            $setupExists = \is_string($setupId) && static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_setup WHERE id = :id', ['id' => $setupId]) !== false;
            static::repository('mn_recommendation_placement_setting')->upsert([[
                'id' => Uuid::fromBytesToHex((string) $row['id']),
                'placement' => (string) $row['placement'],
                'salesChannelId' => Uuid::fromBytesToHex((string) $row['sales_channel_id']),
                'setupId' => $setupExists ? Uuid::fromBytesToHex((string) $setupId) : null,
                // never write back an active row without a setup (R4: a deleted setup switches its placements off)
                'active' => (bool) $row['active'] && $setupExists,
                // every column of the row (FEAT-0002: the box settings), restored as stored
                'boxSettings' => self::storedBoxSettings($row['box_settings'] ?? null),
            ]], static::adminContext());
        }
        $this->keptPlacementRows = null;
        $this->keptPlacementKeys = [];
    }

    /**
     * The box_settings column of a kept row as the DAL field takes it (null when not customised).
     *
     * @return array<mixed>|null
     */
    private static function storedBoxSettings(mixed $json): ?array
    {
        if (!\is_string($json) || $json === '') {
            return null;
        }
        $value = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        return \is_array($value) ? $value : null;
    }
}
