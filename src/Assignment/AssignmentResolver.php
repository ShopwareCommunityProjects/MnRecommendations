<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves the setups that apply to a product in a sales channel (R13, R14).
 * In this order, the first level with assignments wins completely:
 *
 * 1. the product's own assignments;
 * 2. the parent product's assignments (variants);
 * 3. the product's main category in the sales channel (else Shopware's SEO
 *    category), then its ancestors from the deepest to the root.
 *
 * An empty own assignment means "inherit"; there is no per-product opt-out.
 * Results are memoized per request (reset between requests).
 *
 * Public API: stable within a major version (resolve())
 */
class AssignmentResolver implements ResetInterface
{
    /**
     * @var array<string, EffectiveAssignment>
     */
    private array $resolved = [];

    /**
     * @internal
     */
    public function __construct(private readonly AssignmentSource $source)
    {
    }

    public function resolve(string $productId, SalesChannelContext $context): EffectiveAssignment
    {
        $productId = strtolower($productId);
        $key = $productId . '-' . $context->getSalesChannelId() . '-' . $context->getLanguageId();

        return $this->resolved[$key] ??= $this->load($productId, $context);
    }

    public function reset(): void
    {
        $this->resolved = [];
    }

    private function load(string $productId, SalesChannelContext $context): EffectiveAssignment
    {
        $product = $this->source->productAssignments($productId);
        if ($product === null) {
            return EffectiveAssignment::none();
        }
        if ($product['own'] !== []) {
            return EffectiveAssignment::own($product['own']);
        }
        if ($product['parentId'] !== null && $product['parent'] !== []) {
            return EffectiveAssignment::parent($product['parent']);
        }

        $path = $this->source->categoryPath($productId, $context);
        if ($path === []) {
            return EffectiveAssignment::none();
        }

        $assignments = $this->source->categoryAssignments(array_map('strval', array_keys($path)));
        foreach (array_reverse($path, true) as $categoryId => $name) {
            $categoryId = (string) $categoryId;
            if (($assignments[$categoryId] ?? []) !== []) {
                return EffectiveAssignment::category($assignments[$categoryId], $categoryId, $name);
            }
        }

        return EffectiveAssignment::none();
    }
}
