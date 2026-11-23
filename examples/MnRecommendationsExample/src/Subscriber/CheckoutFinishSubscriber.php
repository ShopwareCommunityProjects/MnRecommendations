<?php declare(strict_types=1);

namespace Mn\RecommendationsExample\Subscriber;

use Mn\Recommendations\Core\RecommendationService;
use Mn\RecommendationsExample\Placement\CheckoutFinishPlacement;
use Mn\RecommendationsExample\Placement\FinishPageRecommendations;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Loads the recommendations of the placement `exampleCheckoutFinish` for the
 * finish page. The products just ordered are the sources (variants as their
 * parent); the pipeline never recommends them again.
 *
 * recommendForPlacement() reads the merchandiser's setting for the placement
 * in the sales channel: inactive, no setup or a setup of a type the placement
 * doesn't allow give an empty result. The extension is only added when there
 * is something to show, so the template renders nothing otherwise.
 *
 * The finish page isn't HTTP-cached, so even shopper-specific setups
 * (recently viewed, "exclude products already in cart") render directly.
 */
class CheckoutFinishSubscriber implements EventSubscriberInterface
{
    public const EXTENSION = 'mnRecommendationsExample';

    public function __construct(private readonly RecommendationService $recommendations)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [CheckoutFinishPageLoadedEvent::class => 'onFinishPage'];
    }

    public function onFinishPage(CheckoutFinishPageLoadedEvent $event): void
    {
        $sourceIds = self::orderedProductIds($event->getPage()->getOrder());
        if ($sourceIds === []) {
            return;
        }

        $result = $this->recommendations->recommendForPlacement(
            CheckoutFinishPlacement::NAME,
            $sourceIds,
            $event->getSalesChannelContext(),
            null,
            $event->getRequest(),
        );

        if (!$result->isEmpty()) {
            $event->getPage()->addExtension(self::EXTENSION, new FinishPageRecommendations($result));
        }
    }

    /**
     * The ordered products in order of their position, variants as their parent, without duplicates.
     *
     * @return list<string>
     */
    public static function orderedProductIds(OrderEntity $order): array
    {
        $lineItems = $order->getLineItems()?->filterByType(LineItem::PRODUCT_LINE_ITEM_TYPE)->getElements() ?? [];
        // a copy: the page's own collection keeps its order
        usort($lineItems, static fn (OrderLineItemEntity $a, OrderLineItemEntity $b): int => $a->getPosition() <=> $b->getPosition());

        $ids = [];
        foreach ($lineItems as $lineItem) {
            $parentId = $lineItem->getPayloadValue('parentId');
            $id = \is_string($parentId) && $parentId !== '' ? $parentId : $lineItem->getProductId();
            if (\is_string($id) && $id !== '') {
                $ids[strtolower($id)] = true;
            }
        }

        return array_map('strval', array_keys($ids));
    }
}
