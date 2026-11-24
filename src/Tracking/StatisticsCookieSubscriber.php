<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds "Recommendation statistics" (cookie TrackingConventions::CONSENT_COOKIE)
 * to the statistics group of Shopware's cookie consent (R11). With it, the
 * origin cookie is kept for 7 days (R4b). Added only in sales channels where
 * "Count recommendation statistics" is on (R24), so the cookie configuration
 * hash, and with it the banner, changes only there.
 *
 * @internal
 */
class StatisticsCookieSubscriber implements EventSubscriberInterface
{
    /** Technical name of Shopware's statistics group (CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL). */
    public const STATISTICS_GROUP = 'cookie.groupStatistical';

    public const SNIPPET_NAME = 'mnRecommendations.cookie.statistics';

    public const SNIPPET_DESCRIPTION = 'mnRecommendations.cookie.statisticsDescription';

    public const EXPIRATION_DAYS = 30;

    public function __construct(private readonly TrackingSwitch $trackingSwitch)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [CookieGroupCollectEvent::class => 'onCollect'];
    }

    public function onCollect(CookieGroupCollectEvent $event): void
    {
        if (!$this->trackingSwitch->isEnabled($event->getSalesChannelContext()->getSalesChannelId())) {
            return;
        }

        $group = $event->cookieGroupCollection->get(self::STATISTICS_GROUP);
        if ($group === null) {
            $group = new CookieGroup(self::STATISTICS_GROUP);
            $group->description = 'cookie.groupStatisticalDescription';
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

        $entry = new CookieEntry(TrackingConventions::CONSENT_COOKIE);
        $entry->name = self::SNIPPET_NAME;
        $entry->description = self::SNIPPET_DESCRIPTION;
        $entry->value = TrackingConventions::CONSENT_VALUE;
        $entry->expiration = self::EXPIRATION_DAYS;

        $entries->add($entry);
    }
}
