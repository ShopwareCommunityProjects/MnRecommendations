<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Admin;

use Mn\Recommendations\Assignment\AdminSalesChannelLookup;
use Mn\Recommendations\Assignment\AssignmentResolver;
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
 * Without salesChannelId it uses the first channel the product is visible in.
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
        if (!Uuid::isValid($productId)) {
            return $this->error(Response::HTTP_BAD_REQUEST, 'productId is not a valid id.');
        }
        $productId = strtolower($productId);
        if (!$this->lookup->productExists($productId)) {
            return $this->error(Response::HTTP_NOT_FOUND, 'Product not found.');
        }

        $salesChannelId = $request->query->get('salesChannelId');
        if (\is_string($salesChannelId) && $salesChannelId !== '') {
            if (!Uuid::isValid($salesChannelId)) {
                return $this->error(Response::HTTP_BAD_REQUEST, 'salesChannelId is not a valid id.');
            }
            $salesChannelId = strtolower($salesChannelId);
            if (!$this->lookup->salesChannelExists($salesChannelId)) {
                return $this->error(Response::HTTP_NOT_FOUND, 'Sales channel not found.');
            }
        } else {
            $salesChannelId = $this->lookup->defaultSalesChannelId($productId);
        }

        if ($salesChannelId === null) {
            return new JsonResponse(['productId' => $productId, 'salesChannelId' => null, 'source' => 'none', 'setupIds' => [], 'category' => null]);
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

    private function error(int $status, string $detail): JsonResponse
    {
        return new JsonResponse(['errors' => [['status' => (string) $status, 'detail' => $detail]]], $status);
    }
}
