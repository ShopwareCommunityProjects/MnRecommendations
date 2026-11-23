<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Type\AlsoBought\AlsoBoughtType;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * R11 and R6 for every type and placement, through the rendered storefront:
 * the current product, inactive products and products not visible in the
 * sales channel are never shown.
 *
 * Each case builds its own catalogue, all of the same manufacturer:
 *
 *   CURRENT   the product page shown / the product in the cart
 *   GOOD1/2   active, visible in the base channel S1
 *   INACTIVE  inactive, visible in S1
 *   ELSEWHERE active, visible only in the second channel S2
 *   DELETED   created and deleted again (R6: a viewed product that is gone)
 *
 * and makes the type return all of them as candidates:
 *   recentlyViewed  the shopper viewed all of them (guest cookie, and the table for the logged-in checkout)
 *   alsoBought      co-purchase rows CURRENT → all of them (also CURRENT itself)
 *   ruleBased       same manufacturer
 *
 * Only GOOD1 and GOOD2 may be shown. The placements are shown as a shopper
 * sees them: the Shopping Experiences element on the product page (followed
 * through its widget placeholder for shopper-specific types), the cart,
 * off-canvas and confirm pages, and the automatic block's placeholder.
 */
class HardRulesMatrixTest extends CrossCuttingTestCase
{
    private const ELEMENT = 'mn-recommendations';

    private const TYPES = [RecentlyViewedType::NAME, AlsoBoughtType::NAME, RuleBasedType::NAME];

    /** What the types are made to propose, CURRENT newest / highest. */
    private const CANDIDATES = ['CURRENT', 'INACTIVE', 'ELSEWHERE', 'DELETED', 'GOOD1', 'GOOD2'];

    private const PLACEMENTS = [CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME, AutoRecentlyViewedPlacement::NAME];

    /** @var array<string, string> */
    private array $products = [];

    private bool $coPurchaseWritten = false;

    protected function tearDown(): void
    {
        try {
            if ($this->coPurchaseWritten && isset($this->products['CURRENT'])) {
                static::connection()->executeStatement(
                    'DELETE FROM mn_recommendation_co_purchase WHERE product_id = :id',
                    ['id' => Uuid::fromHexToBytes($this->products['CURRENT'])],
                );
            }
            $this->coPurchaseWritten = false;
            if (isset($this->products['CURRENT'])) {
                // the layout is deleted before the product (created later)
                static::repository('product')->update([['id' => $this->products['CURRENT'], 'cmsPageId' => null]], static::adminContext());
            }
            $this->products = [];
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        foreach (self::TYPES as $type) {
            foreach ([self::ELEMENT, CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME] as $placement) {
                yield $type . ' × ' . $placement => [$type, $placement];
            }
        }
        // the automatic block allows recently viewed only
        yield RecentlyViewedType::NAME . ' × ' . AutoRecentlyViewedPlacement::NAME => [RecentlyViewedType::NAME, AutoRecentlyViewedPlacement::NAME];
    }

    #[DataProvider('cases')]
    public function testOnlyActiveVisibleOtherProductsAreShown(string $type, string $placement): void
    {
        $this->keepPlacementSettings(self::PLACEMENTS, [static::salesChannelId()]);
        $setupId = $this->createCatalogueAndSetup($type);

        $shown = match ($placement) {
            self::ELEMENT => $this->onProductPageElement($setupId, $type),
            CartPlacement::NAME => $this->onCartPage($setupId),
            OffcanvasCartPlacement::NAME => $this->onOffcanvasCart($setupId),
            CheckoutPlacement::NAME => $this->onConfirmPage($setupId),
            AutoRecentlyViewedPlacement::NAME => $this->inAutomaticBlock($setupId),
            default => throw new \LogicException($placement),
        };

        $names = array_flip($this->products);
        $shownNames = array_map(static fn (string $id): string => $names[$id] ?? $id, $shown);
        sort($shownNames);
        static::assertSame(['GOOD1', 'GOOD2'], $shownNames, $type . ' in ' . $placement);
    }

    public function testTheAutomaticBlockShowsNothingForASetupOfAnotherType(): void
    {
        // a ruleBased setup that shows products elsewhere, configured for the automatic block anyway
        $this->keepPlacementSettings(self::PLACEMENTS, [static::salesChannelId()]);
        $setupId = $this->createCatalogueAndSetup(RuleBasedType::NAME);
        static::assertNotSame([], $this->onProductPageElement($setupId, RuleBasedType::NAME), 'the setup shows products in an element');

        $this->newBrowser();
        $this->setPlacement(AutoRecentlyViewedPlacement::NAME, static::salesChannelId(), $setupId);
        $this->giveConsentAndHistory();
        $html = $this->page(static::storefrontUrl() . '/detail/' . $this->products['GOOD1']);

        static::assertSame('', $this->followPlaceholder($html, AutoRecentlyViewedPlacement::NAME, static::storefrontUrl()));
    }

    /**
     * R6 with variants: the history holds the sibling V2 while the shopper is on V1.
     */
    public function testRecentlyViewedDoesNotShowASiblingVariantOfTheCurrentOne(): void
    {
        $setupId = $this->createCatalogueAndSetup(RecentlyViewedType::NAME);
        $parentId = $this->createProduct(['name' => 'MN-REC T14 parent']);
        $optionGroupId = $this->create('property_group', ['name' => 'MN-REC T14 size']);
        $v1 = $this->createProduct(['parentId' => $parentId, 'options' => [['name' => 'S', 'groupId' => $optionGroupId]]]);
        $v2 = $this->createProduct(['parentId' => $parentId, 'options' => [['name' => 'M', 'groupId' => $optionGroupId]]]);

        $now = self::nowMs();
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        $this->cookies[GuestHistoryCookie::NAME] = GuestHistoryCookie::encode(RecentlyViewedList::fromEntries([
            $v2 => $now - 1000,
            $parentId => $now - 2000,
            $this->products['GOOD1'] => $now - 3000,
        ], $now));

        $html = $this->page(static::storefrontUrl() . '/detail/' . $v1);
        // V1 uses the default layout: show the setup through the widget as the element would
        $response = $this->request('GET', static::storefrontUrl() . '/widgets/mn-recommendations?' . http_build_query([
            'placement' => self::ELEMENT,
            'setupId' => $setupId,
            'productId' => $v1,
            'parentProductId' => $parentId,
        ]), xhr: true);
        static::assertNotSame('', $html);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame([$this->products['GOOD1']], self::shownProducts((string) $response->getContent(), self::ELEMENT));
    }

    private function createCatalogueAndSetup(string $type): string
    {
        $manufacturerId = $this->create('product_manufacturer', ['name' => 'MN-REC T14 manufacturer']);
        $visibleIn = static fn (string $salesChannelId): array => ['visibilities' => [['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]]];
        // product numbers in this order: ruleBased sorts ties by number
        foreach (['CURRENT' => [], 'GOOD1' => [], 'GOOD2' => [], 'INACTIVE' => ['active' => false], 'ELSEWHERE' => $visibleIn(static::secondSalesChannelId())] as $name => $extra) {
            $this->products[$name] = $this->createProduct([
                'productNumber' => 'MN-REC-T14-' . Uuid::randomHex() . '-' . $name,
                'name' => 'MN-REC T14 ' . $name,
                'manufacturerId' => $manufacturerId,
                ...$extra,
            ]);
        }

        // R6: a product the shopper viewed (or that was bought together) and that was deleted since
        $deleted = $this->createProduct(['name' => 'MN-REC T14 DELETED', 'manufacturerId' => $manufacturerId]);
        static::repository('product')->delete([['id' => $deleted]], static::adminContext());
        $this->products['DELETED'] = $deleted;

        $config = match ($type) {
            RuleBasedType::NAME => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            default => ['v' => 1],
        };
        $setupId = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC T14 ' . $type,
            'type' => $type,
            'config' => $config,
            'maxProducts' => 8,
            'active' => true,
        ]);

        if ($type === AlsoBoughtType::NAME) {
            $count = 20;
            foreach (self::CANDIDATES as $name) {
                static::connection()->insert('mn_recommendation_co_purchase', [
                    'sales_channel_id' => Uuid::fromHexToBytes(static::salesChannelId()),
                    'product_id' => Uuid::fromHexToBytes($this->products['CURRENT']),
                    'related_product_id' => Uuid::fromHexToBytes($this->products[$name]),
                    'order_count' => $count--,
                    'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
                ]);
            }
            $this->coPurchaseWritten = true;
        }

        return $setupId;
    }

    /**
     * Consent and a guest history with all products of the catalogue, CURRENT newest.
     */
    private function giveConsentAndHistory(): void
    {
        $now = self::nowMs();
        $entries = [];
        foreach (self::CANDIDATES as $age => $name) {
            $entries[$this->products[$name]] = $now - 1000 * ($age + 1);
        }
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        $this->cookies[GuestHistoryCookie::NAME] = GuestHistoryCookie::encode(RecentlyViewedList::fromEntries($entries, $now));
    }

    /**
     * @return list<string>
     */
    private function onProductPageElement(string $setupId, string $type): array
    {
        $this->giveConsentAndHistory();
        static::repository('product')->update([['id' => $this->products['CURRENT'], 'cmsPageId' => $this->createProductLayout($setupId)]], static::adminContext());

        $html = $this->page(static::storefrontUrl() . '/detail/' . $this->products['CURRENT']);
        if ($type === RecentlyViewedType::NAME) {
            // shopper-specific: the element is a placeholder for the widget route
            static::assertSame([], self::shownProducts($html, self::ELEMENT));
            $html = $this->followPlaceholder($html, self::ELEMENT, static::storefrontUrl());
        }

        return self::shownProducts($html, self::ELEMENT);
    }

    /**
     * @return list<string>
     */
    private function onCartPage(string $setupId): array
    {
        $this->setPlacement(CartPlacement::NAME, static::salesChannelId(), $setupId);
        $this->giveConsentAndHistory();
        $this->addToCart($this->products['CURRENT']);

        return self::shownProducts($this->page(static::storefrontUrl() . '/checkout/cart'), CartPlacement::NAME);
    }

    /**
     * @return list<string>
     */
    private function onOffcanvasCart(string $setupId): array
    {
        $this->setPlacement(OffcanvasCartPlacement::NAME, static::salesChannelId(), $setupId);
        $this->giveConsentAndHistory();
        $this->addToCart($this->products['CURRENT']);

        $response = $this->request('GET', static::storefrontUrl() . '/checkout/offcanvas', xhr: true);
        static::assertSame(200, $response->getStatusCode());

        return self::shownProducts((string) $response->getContent(), OffcanvasCartPlacement::NAME);
    }

    /**
     * @return list<string>
     */
    private function onConfirmPage(string $setupId): array
    {
        $this->setPlacement(CheckoutPlacement::NAME, static::salesChannelId(), $setupId);
        $customer = $this->createCustomer();
        // a logged-in customer's history is in the table
        $now = self::nowMs();
        foreach (self::CANDIDATES as $age => $name) {
            static::connection()->insert(DbalRecentlyViewedStore::TABLE, [
                'customer_id' => Uuid::fromHexToBytes($customer['id']),
                'product_id' => Uuid::fromHexToBytes($this->products[$name]),
                'viewed_at' => DbalRecentlyViewedStore::toDateTime($now - 1000 * ($age + 1)),
            ]);
        }
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        $this->login($customer['email']);
        $this->addToCart($this->products['CURRENT']);

        return self::shownProducts($this->page(static::storefrontUrl() . '/checkout/confirm'), CheckoutPlacement::NAME);
    }

    /**
     * @return list<string>
     */
    private function inAutomaticBlock(string $setupId): array
    {
        $this->setPlacement(AutoRecentlyViewedPlacement::NAME, static::salesChannelId(), $setupId);
        $this->giveConsentAndHistory();
        $html = $this->page(static::storefrontUrl() . '/detail/' . $this->products['CURRENT']);

        return self::shownProducts($this->followPlaceholder($html, AutoRecentlyViewedPlacement::NAME, static::storefrontUrl()), AutoRecentlyViewedPlacement::NAME);
    }
}
