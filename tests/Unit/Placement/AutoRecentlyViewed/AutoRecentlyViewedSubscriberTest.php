<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Placement\AutoRecentlyViewed;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The automatic recently-viewed block's decision per rendered page (R29).
 */
class AutoRecentlyViewedSubscriberTest extends TestCase
{
    private const SETUP_ID = '0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4';

    private const TAG = 'mn-recommendation-placement-autoRecentlyViewed';

    /** @var list<string> */
    private array $tags = [];

    /** @var list<array{string, string}> placement and sales channel asked for */
    private array $settingsQueries = [];

    private SalesChannelContext $context;

    /** The rendered request is the main request unless a test passes its own stack. */
    private RequestStack $stack;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->stack = new RequestStack();
    }

    public function testSubscribesToTheStorefrontRenderEvent(): void
    {
        static::assertSame([StorefrontRenderEvent::class => 'onRender'], AutoRecentlyViewedSubscriber::getSubscribedEvents());
    }

    public function testPlacement(): void
    {
        $placement = new AutoRecentlyViewedPlacement();

        static::assertSame('autoRecentlyViewed', $placement->getName());
        static::assertSame(['recentlyViewed'], $placement->allowedTypes());
        static::assertTrue($placement->supportsSalesChannelSwitch());
        static::assertSame('mn-recommendations.placements.autoRecentlyViewed.label', $placement->getLabelSnippet());
    }

    /**
     * @return iterable<string, array{array{setupId: ?string, active: bool}|null}>
     */
    public static function inactiveSettings(): iterable
    {
        yield 'no row (after installation)' => [null];
        yield 'inactive row' => [['setupId' => self::SETUP_ID, 'active' => false]];
        yield 'active row without a setup' => [['setupId' => null, 'active' => true]];
    }

    /**
     * @param array{setupId: ?string, active: bool}|null $setting
     */
    #[DataProvider('inactiveSettings')]
    public function testOffWithoutAnActiveSettingWithSetup(?array $setting): void
    {
        $event = $this->render('frontend.home.page');

        $this->subscriber($setting)->onRender($event);

        static::assertArrayNotHasKey(AutoRecentlyViewedSubscriber::TEMPLATE_VARIABLE, $event->getParameters());
        // the page still carries the placement tag, so switching the block on reaches cached pages
        static::assertSame([self::TAG], $this->tags);
        static::assertSame([['autoRecentlyViewed', $this->context->getSalesChannelId()]], $this->settingsQueries);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shownRoutes(): iterable
    {
        yield 'home' => ['frontend.home.page', '/'];
        yield 'category' => ['frontend.navigation.page', '/navigation/0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4'];
        yield 'product' => ['frontend.detail.page', '/detail/0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4'];
        yield 'cart' => ['frontend.checkout.cart.page', '/checkout/cart'];
        yield 'landing page' => ['frontend.landing.page', '/landingPage/0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4'];
        yield 'search' => ['frontend.search.page', '/search'];
    }

    #[DataProvider('shownRoutes')]
    public function testActiveAddsTheVariableAndTheCacheTag(string $route, string $path): void
    {
        $event = $this->render($route, $path);

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true])->onRender($event);

        static::assertSame(self::SETUP_ID, $event->getParameter(AutoRecentlyViewedSubscriber::TEMPLATE_VARIABLE));
        static::assertSame([self::TAG], $this->tags);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function excludedRoutes(): iterable
    {
        yield 'confirm' => ['frontend.checkout.confirm.page', '/checkout/confirm'];
        yield 'finish' => ['frontend.checkout.finish.page', '/checkout/finish'];
        yield 'account home' => ['frontend.account.home.page', '/account'];
        yield 'account login' => ['frontend.account.login.page', '/account/login'];
        yield 'account orders' => ['frontend.account.order.page', '/account/order'];
        yield 'account profile' => ['frontend.account.profile.page', '/account/profile'];
        yield 'account register' => ['frontend.account.register.page', '/account/register'];
        yield 'account address' => ['frontend.account.address.page', '/account/address'];
    }

    #[DataProvider('excludedRoutes')]
    public function testExcludedRoutesGetNothing(string $route, string $path): void
    {
        $event = $this->render($route, $path);

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true])->onRender($event);

        $this->assertNothing($event);
    }

    public function testXhrRequestGetsNothing(): void
    {
        $event = $this->render('frontend.home.page', '/', static function (Request $request): void {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        });

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true])->onRender($event);

        $this->assertNothing($event);
    }

    public function testXmlHttpRequestRouteGetsNothing(): void
    {
        $event = $this->render('frontend.cms.navigation.page', '/widgets/cms/navigation/0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4', static function (Request $request): void {
            $request->attributes->set('XmlHttpRequest', true);
        });

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true])->onRender($event);

        $this->assertNothing($event);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function widgetRoutes(): iterable
    {
        yield 'widget' => ['frontend.mn-recommendations.widget', '/widgets/mn-recommendations'];
        yield 'checkout info widget' => ['frontend.checkout.info', '/widgets/checkout/info'];
        yield 'ESI footer' => ['frontend.footer', '/_esi/global/footer'];
        yield 'ESI header' => ['frontend.header', '/_esi/global/header'];
    }

    #[DataProvider('widgetRoutes')]
    public function testWidgetAndEsiRequestsGetNothing(string $route, string $path): void
    {
        $event = $this->render($route, $path);

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true])->onRender($event);

        $this->assertNothing($event);
    }

    public function testSubRequestGetsNothing(): void
    {
        $main = Request::create('/');
        $main->attributes->set('_route', 'frontend.home.page');
        $event = $this->render('frontend.home.page');
        $stack = new RequestStack();
        $stack->push($main);
        $stack->push($event->getRequest());

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true], $stack)->onRender($event);

        $this->assertNothing($event);
    }

    public function testRecentlyViewedElementOnThePageSuppressesTheBlock(): void
    {
        $event = $this->render('frontend.detail.page', '/detail/0190f1b2c3d4e5f6a7b8c9d0e1f2a3b4', static function (Request $request): void {
            $request->attributes->set(RecommendationsCmsElementResolver::RECENTLY_VIEWED_ATTRIBUTE, true);
        });

        $this->subscriber(['setupId' => self::SETUP_ID, 'active' => true])->onRender($event);

        $this->assertNothing($event);
    }

    public function testOtherPlacementsDoNotSwitchTheBlockOn(): void
    {
        $event = $this->render('frontend.home.page');

        $this->subscriber(null, null, ['cart' => ['setupId' => self::SETUP_ID, 'active' => true]])->onRender($event);

        static::assertArrayNotHasKey(AutoRecentlyViewedSubscriber::TEMPLATE_VARIABLE, $event->getParameters());
    }

    private function assertNothing(StorefrontRenderEvent $event): void
    {
        static::assertArrayNotHasKey(AutoRecentlyViewedSubscriber::TEMPLATE_VARIABLE, $event->getParameters());
        static::assertSame([], $this->tags);
        static::assertSame([], $this->settingsQueries, 'the placement settings are not read');
    }

    private function render(string $route, string $path = '/', ?\Closure $configure = null): StorefrontRenderEvent
    {
        $request = Request::create($path);
        $request->attributes->set('_route', $route);
        if ($configure !== null) {
            $configure($request);
        }
        $this->stack->push($request);

        return new StorefrontRenderEvent('@Storefront/storefront/page/content/index.html.twig', [], $request, $this->context);
    }

    /**
     * @param array{setupId: ?string, active: bool}|null $autoSetting
     * @param array<string, array{setupId: ?string, active: bool}> $otherSettings
     */
    private function subscriber(?array $autoSetting, ?RequestStack $stack = null, array $otherSettings = []): AutoRecentlyViewedSubscriber
    {
        $settings = $otherSettings;
        if ($autoSetting !== null) {
            $settings[AutoRecentlyViewedPlacement::NAME] = $autoSetting;
        }

        $placementSettings = $this->createMock(PlacementSettings::class);
        $placementSettings->method('activeSetupId')->willReturnCallback(function (string $placement, string $salesChannelId) use ($settings): ?string {
            $this->settingsQueries[] = [$placement, $salesChannelId];
            $setting = $settings[$placement] ?? null;

            return $setting !== null && $setting['active'] ? $setting['setupId'] : null;
        });

        $tagCollector = $this->createMock(CacheTagCollector::class);
        $tagCollector->method('addTag')->willReturnCallback(function (string ...$tags): void {
            array_push($this->tags, ...$tags);
        });

        return new AutoRecentlyViewedSubscriber($placementSettings, $tagCollector, $stack ?? $this->stack);
    }
}
