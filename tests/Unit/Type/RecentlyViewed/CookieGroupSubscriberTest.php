<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Type\RecentlyViewed\CookieGroupSubscriber;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\Request;

/**
 * The consent entry in the comfort-features group (R2).
 */
class CookieGroupSubscriberTest extends TestCase
{
    public function testSubscribesToTheCollectEvent(): void
    {
        static::assertArrayHasKey(CookieGroupCollectEvent::class, CookieGroupSubscriber::getSubscribedEvents());
    }

    public function testAddsTheEntryToTheComfortGroup(): void
    {
        $comfort = new CookieGroup('cookie.groupComfortFeatures');
        $comfort->setEntries(new CookieEntryCollection());
        $event = new CookieGroupCollectEvent(new CookieGroupCollection([$comfort]), new Request(), Generator::generateSalesChannelContext());

        (new CookieGroupSubscriber())->onCollect($event);

        $entry = $comfort->getEntries()?->get(ConsentCookie::NAME);
        static::assertNotNull($entry);
        static::assertSame('mn-recently-viewed', $entry->cookie);
        static::assertSame('mnRecommendations.cookie.recentlyViewed', $entry->name);
        static::assertSame('1', $entry->value);
        static::assertSame(30, $entry->expiration);
        static::assertFalse($entry->hidden);
    }

    public function testCreatesTheComfortGroupIfMissing(): void
    {
        $groups = new CookieGroupCollection();
        (new CookieGroupSubscriber())->onCollect(new CookieGroupCollectEvent($groups, new Request(), Generator::generateSalesChannelContext()));

        static::assertNotNull($groups->get('cookie.groupComfortFeatures')?->getEntries()?->get(ConsentCookie::NAME));
    }

    public function testSnippetsExistInEnglishAndGerman(): void
    {
        foreach (['en-GB' => 'Recently viewed products', 'de-DE' => 'Zuletzt angesehene Produkte'] as $locale => $label) {
            $file = \dirname(__DIR__, 4) . '/src/Resources/snippet/mn-recommendations-cookie.' . $locale . '.json';
            $snippets = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
            static::assertIsArray($snippets);
            static::assertSame($label, $snippets['mnRecommendations']['cookie']['recentlyViewed'] ?? null);
            static::assertIsString($snippets['mnRecommendations']['cookie']['recentlyViewedDescription'] ?? null);
        }
    }
}
