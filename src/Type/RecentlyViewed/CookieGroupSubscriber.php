<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds "Recently viewed products" (cookie ConsentCookie::NAME) to the
 * comfort-features group of Shopware's cookie consent (R2), like the
 * wishlist's "wishlist-enabled".
 *
 * @internal
 */
class CookieGroupSubscriber implements EventSubscriberInterface
{
    /** Technical name of Shopware's comfort-features group (CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES). */
    public const COMFORT_GROUP = 'cookie.groupComfortFeatures';

    public const SNIPPET_NAME = 'mnRecommendations.cookie.recentlyViewed';

    public const SNIPPET_DESCRIPTION = 'mnRecommendations.cookie.recentlyViewedDescription';

    public static function getSubscribedEvents(): array
    {
        return [CookieGroupCollectEvent::class => 'onCollect'];
    }

    public function onCollect(CookieGroupCollectEvent $event): void
    {
        $group = $event->cookieGroupCollection->get(self::COMFORT_GROUP);
        if ($group === null) {
            $group = new CookieGroup(self::COMFORT_GROUP);
            $event->cookieGroupCollection->add($group);
        }

        if ($group->getCookie() !== null) {
            // a group that is a cookie itself can't have entries
            return;
        }

        $entries = $group->getEntries();
        if ($entries === null) {
            $entries = new CookieEntryCollection();
            $group->setEntries($entries);
        }

        $entry = new CookieEntry(ConsentCookie::NAME);
        $entry->name = self::SNIPPET_NAME;
        $entry->description = self::SNIPPET_DESCRIPTION;
        $entry->value = ConsentCookie::VALUE;
        $entry->expiration = ConsentCookie::EXPIRATION_DAYS;

        $entries->add($entry);
    }
}
