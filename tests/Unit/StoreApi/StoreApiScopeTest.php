<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\StoreApi;

use Mn\Recommendations\StoreApi\StoreApiScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminSalesChannelApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * The one check of every Store API branch (R21, LRN-0033): store-api scope, no administration proxy.
 */
class StoreApiScopeTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function scopes(): iterable
    {
        yield 'store-api' => [['store-api'], true];
        yield 'store-api as a string' => ['store-api', true];
        yield 'storefront' => [['storefront'], false];
        yield 'admin api' => [['api'], false];
        yield 'no scope' => [null, false];
    }

    #[DataProvider('scopes')]
    public function testOnlyTheStoreApiScopeCounts(mixed $scope, bool $expected): void
    {
        $request = new Request();
        if ($scope !== null) {
            $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, $scope);
        }
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, new Context(new SalesChannelApiSource('0189e8a8b3b07c8e9b0f1d5c1a2b3c4d')));

        static::assertSame($expected, StoreApiScope::isStoreApiRequest($request));
    }

    public function testNoRequestIsNotAStoreApiRequest(): void
    {
        static::assertFalse(StoreApiScope::isStoreApiRequest(null));
    }

    public function testTheAdministrationProxyIsExcludedThroughTheContext(): void
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['store-api']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, new Context(new AdminSalesChannelApiSource('0189e8a8b3b07c8e9b0f1d5c1a2b3c4d', Context::createDefaultContext())));

        static::assertFalse(StoreApiScope::isStoreApiRequest($request));
    }

    public function testTheAdministrationProxyIsExcludedThroughTheSalesChannelContext(): void
    {
        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getContext')->willReturn(new Context(new AdminSalesChannelApiSource('0189e8a8b3b07c8e9b0f1d5c1a2b3c4d', Context::createDefaultContext())));
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['store-api']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContext);

        static::assertFalse(StoreApiScope::isStoreApiRequest($request));
    }
}
