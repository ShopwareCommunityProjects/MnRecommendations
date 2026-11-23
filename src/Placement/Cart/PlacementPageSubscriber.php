<?php declare(strict_types=1);

namespace Mn\Recommendations\Placement\Cart;

use Mn\Recommendations\Core\RecommendationService;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Offcanvas\OffcanvasCartPageLoadedEvent;
use Shopware\Storefront\Page\Page;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Loads the recommendations of the placements `cart`, `offcanvasCart` and
 * `checkout` for their pages (R17, R18). The page's cart is the source and,
 * with "already in cart", the exclusion, so no extra cart load is needed.
 * Products in the cart are passed as sources with variants normalized to
 * their parent; the pipeline drops sources and their variant families.
 *
 * The extension `mnRecommendations` (PlacementRecommendations) is only added
 * when the placement is active in the sales channel and the result isn't
 * empty (R19, R20). An empty cart asks nothing: the off-canvas cart is
 * reloaded on every add to cart, so it stays one settings query at most (R28).
 *
 * These pages aren't HTTP-cached, so shopper-specific results are rendered directly.
 *
 * @internal
 */
class PlacementPageSubscriber implements EventSubscriberInterface
{
    public const EXTENSION = 'mnRecommendations';

    public function __construct(private readonly RecommendationService $recommendations)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutCartPageLoadedEvent::class => 'onCartPage',
            OffcanvasCartPageLoadedEvent::class => 'onOffcanvasCartPage',
            CheckoutConfirmPageLoadedEvent::class => 'onConfirmPage',
        ];
    }

    public function onCartPage(CheckoutCartPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $this->addRecommendations(CartPlacement::NAME, $page, $page->getCart(), $event->getSalesChannelContext(), $event->getRequest());
    }

    public function onOffcanvasCartPage(OffcanvasCartPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $this->addRecommendations(OffcanvasCartPlacement::NAME, $page, $page->getCart(), $event->getSalesChannelContext(), $event->getRequest());
    }

    public function onConfirmPage(CheckoutConfirmPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $this->addRecommendations(CheckoutPlacement::NAME, $page, $page->getCart(), $event->getSalesChannelContext(), $event->getRequest());
    }

    /**
     * The products in the cart (also inside containers) in cart order,
     * variants normalized to their parent, without duplicates.
     *
     * @return list<string>
     */
    public static function sourceProductIds(Cart $cart): array
    {
        $ids = [];
        foreach ($cart->getLineItems()->filterFlatByType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $lineItem) {
            $parentId = $lineItem->getPayloadValue('parentId');
            $id = \is_string($parentId) && $parentId !== '' ? $parentId : $lineItem->getReferencedId();
            if (\is_string($id) && $id !== '') {
                $id = strtolower($id);
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private function addRecommendations(string $placement, Page $page, Cart $cart, SalesChannelContext $context, Request $request): void
    {
        $sourceIds = self::sourceProductIds($cart);
        if ($sourceIds === []) {
            return;
        }

        $result = $this->recommendations->recommendForPlacement($placement, $sourceIds, $context, $cart, $request);
        if ($result->isEmpty()) {
            return;
        }

        $page->addExtension(self::EXTENSION, new PlacementRecommendations($result));
    }
}
