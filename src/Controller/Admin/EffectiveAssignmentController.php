<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Admin;

use Mn\Recommendations\Assignment\AdminSalesChannelLookup;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Assignment\AssignmentSource;
use Mn\Recommendations\Assignment\EffectiveAssignment;
use Mn\Recommendations\Assignment\ProductLevelAssignment;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Which setups apply to a product and where they come from, for the product
 * card in the administration (R15):
 *
 *   GET /api/_action/mn-recommendations/effective-assignment/{productId}?salesChannelId=
 *   {"productId", "salesChannelId", "source": "own|parent|category|none", "setupIds": [...],
 *    "category": {"id", "name"}|null}
 *
 * Ids are accepted in any case and returned in lowercase.
 * Without salesChannelId it uses the first channel the product is visible in,
 * else the first storefront channel. If the shop has none, only the product's
 * own and its parent's assignments are resolved (salesChannelId null).
 * The category name is in the administration's content language if the
 * channel offers it, else in the channel's default language.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class EffectiveAssignmentController extends AbstractController
{
    public function __construct(
        private readonly AssignmentResolver $resolver,
        private readonly AdminSalesChannelLookup $lookup,
        private readonly AbstractSalesChannelContextFactory $contextFactory,
        private readonly AssignmentSource $source,
    ) {
    }

    #[Route(
        path: '/api/_action/mn-recommendations/effective-assignment/{productId}',
        name: 'api.action.mn-recommendations.effective-assignment',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['product:read']],
        methods: ['GET'],
    )]
    public function effectiveAssignment(string $productId, Request $request, Context $context): JsonResponse
    {
        $productId = strtolower($productId);
        if (!Uuid::isValid($productId)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'productId is not a valid id.');
        }
        if (!$this->lookup->productExists($productId)) {
            return $this->error(Response::HTTP_NOT_FOUND, 'Product not found.');
        }

        $salesChannelId = $request->query->get('salesChannelId');
        if (\is_string($salesChannelId) && $salesChannelId !== '') {
            $salesChannelId = strtolower($salesChannelId);
            if (!Uuid::isValid($salesChannelId)) {
                return $this->error(Response::HTTP_BAD_REQUEST, 'salesChannelId is not a valid id.');
            }
            if (!$this->lookup->salesChannelExists($salesChannelId)) {
                return $this->error(Response::HTTP_NOT_FOUND, 'Sales channel not found.');
            }
        } else {
            $salesChannelId = $this->lookup->defaultSalesChannelId($productId);
        }

        if ($salesChannelId === null) {
            return new JsonResponse([
                'productId' => $productId,
                'salesChannelId' => null,
                ...$this->withoutSalesChannel($productId)->jsonSerialize(),
            ]);
        }

        $salesChannelContext = $this->contextFactory->create(Uuid::randomHex(), $salesChannelId, [
            SalesChannelContextService::LANGUAGE_ID => $this->lookup->languageId($salesChannelId, $context->getLanguageId()),
        ]);

        return new JsonResponse([
            'productId' => $productId,
            'salesChannelId' => $salesChannelId,
            ...$this->resolver->resolve($productId, $salesChannelContext)->jsonSerialize(),
        ]);
    }

    /**
     * Without any sales channel only the product levels can be resolved.
     */
    private function withoutSalesChannel(string $productId): EffectiveAssignment
    {
        $product = $this->source->productAssignments($productId);

        return ($product === null ? null : ProductLevelAssignment::resolve($product)) ?? EffectiveAssignment::none();
    }

    private function error(int $status, string $detail): JsonResponse
    {
        return new JsonResponse(['errors' => [['status' => (string) $status, 'detail' => $detail]]], $status);
    }
}
