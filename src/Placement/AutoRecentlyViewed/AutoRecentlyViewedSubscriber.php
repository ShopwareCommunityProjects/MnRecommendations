<?php declare(strict_types=1);

namespace Mn\Recommendations\Placement\AutoRecentlyViewed;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\PlacementSettings;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Decides per rendered storefront page whether the automatic recently-viewed
 * block is shown above the footer (R29). The block is shown when:
 *
 * 1. the request is a full page: the main request, not an XHR, widget or ESI request;
 * 2. the route isn't the confirm or finish page or a customer account route;
 * 3. no recently-viewed Shopping Experiences element is rendered on the page
 *    (request attribute RecommendationsCmsElementResolver::RECENTLY_VIEWED_ATTRIBUTE);
 * 4. the placement is active in the sales channel with a setup.
 *
 * Then the template variable `mnAutoRecentlyViewed` (the setup id) is set;
 * base.html.twig renders a placeholder that the widget route fills, so the
 * page stays the same for every shopper (HTTP cache).
 *
 * Pages passing 1–3 carry the cache tag mn-recommendation-placement-autoRecentlyViewed
 * whether the placement is active or not, so switching the block on or off,
 * or choosing another setup, reaches pages that are already cached.
 *
 * @internal
 */
class AutoRecentlyViewedSubscriber implements EventSubscriberInterface
{
    public const TEMPLATE_VARIABLE = 'mnAutoRecentlyViewed';

    /** Routes that never show the block (R29). */
    public const EXCLUDED_ROUTES = [
        'frontend.checkout.confirm.page',
        'frontend.checkout.finish.page',
    ];

    /** Route name prefixes that never show the block (the customer account, R29). */
    public const EXCLUDED_ROUTE_PREFIXES = ['frontend.account.'];

    /** Paths of partial responses (widgets and ESI fragments such as header and footer). */
    private const PARTIAL_PATH_PREFIXES = ['/widgets/', '/_esi/'];

    public function __construct(
        private readonly PlacementSettings $placementSettings,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [StorefrontRenderEvent::class => 'onRender'];
    }

    public function onRender(StorefrontRenderEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->isFullPage($request) || self::isExcludedRoute($request)) {
            return;
        }

        // a recently-viewed element on the page already shows the list
        if ($request->attributes->getBoolean(RecommendationsCmsElementResolver::RECENTLY_VIEWED_ATTRIBUTE)) {
            return;
        }

        $this->cacheTagCollector->addTag(RecommendationCacheInvalidator::placementTag(AutoRecentlyViewedPlacement::NAME));

        $setupId = $this->placementSettings->activeSetupId(
            AutoRecentlyViewedPlacement::NAME,
            $event->getSalesChannelContext()->getSalesChannelId(),
        );
        if ($setupId === null) {
            return;
        }

        $event->setParameter(self::TEMPLATE_VARIABLE, $setupId);
    }

    private function isFullPage(Request $request): bool
    {
        $main = $this->requestStack->getMainRequest();
        if ($main !== null && $main !== $request) {
            return false;
        }

        if ($request->isXmlHttpRequest() || $request->attributes->get('XmlHttpRequest') === true) {
            return false;
        }

        $path = $request->getPathInfo();
        foreach (self::PARTIAL_PATH_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }

        return true;
    }

    private static function isExcludedRoute(Request $request): bool
    {
        $route = $request->attributes->get('_route');
        if (!\is_string($route) || $route === '') {
            return false;
        }

        if (\in_array($route, self::EXCLUDED_ROUTES, true)) {
            return true;
        }

        foreach (self::EXCLUDED_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
