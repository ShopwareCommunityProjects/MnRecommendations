<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Tracking;

use Mn\Recommendations\Tracking\StatisticsCookieSubscriber;
use Mn\Recommendations\Tracking\TrackingConventions;
use Mn\Recommendations\Tracking\TrackingSwitch;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\HttpFoundation\Request;

/**
 * R11: the "Statistics" consent entry; R24: only where counting is on.
 */
class StatisticsCookieSubscriberTest extends TestCase
{
    private const OTHER_CHANNEL = '0190a6f1e3b37c0a9d5a8e3c2b1a0f02';

    public function testAddsTheEntryToTheStatisticsGroupWhenSwitchedOn(): void
    {
        $statistics = new CookieGroup('cookie.groupStatistical');
        $statistics->setEntries(new CookieEntryCollection());
        $groups = new CookieGroupCollection([$statistics]);

        $this->subscriber(true)->onCollect($this->event($groups));

        $entry = $statistics->getEntries()?->get('mn-recommendation-statistics');
        static::assertNotNull($entry);
        static::assertSame('mnRecommendations.cookie.statistics', $entry->name);
        static::assertSame('mnRecommendations.cookie.statisticsDescription', $entry->description);
        static::assertSame('1', $entry->value);
        static::assertSame(30, $entry->expiration);
        static::assertFalse($entry->hidden);
    }

    public function testCreatesTheStatisticsGroupIfMissing(): void
    {
        $groups = new CookieGroupCollection();

        $this->subscriber(true)->onCollect($this->event($groups));

        static::assertNotNull($groups->get('cookie.groupStatistical')?->getEntries()?->get('mn-recommendation-statistics'));
    }

    public function testNoEntryWhenSwitchedOffForTheSalesChannel(): void
    {
        $statistics = new CookieGroup('cookie.groupStatistical');
        $statistics->setEntries(new CookieEntryCollection());
        $groups = new CookieGroupCollection([$statistics]);

        // on for all sales channels and for another one, off for the event's sales channel
        $this->subscriber(false)->onCollect($this->event($groups));

        static::assertCount(0, $statistics->getEntries() ?? []);
        static::assertCount(1, $groups);
    }

    private function event(CookieGroupCollection $groups): CookieGroupCollectEvent
    {
        return new CookieGroupCollectEvent($groups, new Request(), Generator::generateSalesChannelContext());
    }

    private function subscriber(bool $enabledForEventChannel): StatisticsCookieSubscriber
    {
        $channel = Generator::generateSalesChannelContext()->getSalesChannelId();
        $key = TrackingConventions::CONFIG_KEY;

        return new StatisticsCookieSubscriber(new TrackingSwitch(new StaticSystemConfigService([
            $key => true,
            self::OTHER_CHANNEL => [$key => true],
            $channel => [$key => $enabledForEventChannel],
        ])));
    }
}
