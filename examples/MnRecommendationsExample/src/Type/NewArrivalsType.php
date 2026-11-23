<?php declare(strict_types=1);

namespace Mn\RecommendationsExample\Type;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Type `exampleNewArrivals`: products added to the shop in the last N days
 * (config "days", default 30) that share a category with the source products,
 * newest first.
 *
 * Shows what a type has to do, and what it doesn't: it returns ranked ids
 * only. The pipeline drops the current and source products, inactive and
 * invisible products, applies the setup's exclusions, loads the products and
 * cuts the list to the setup's maximum.
 *
 * HTTP cache: pages rendering this type directly carry the tags of the
 * setup and of the shown products, not of products that become new later.
 * A product added (or one getting older than the window) therefore appears
 * on (or disappears from) a cached page only when that page is invalidated
 * for another reason or its cache expires. A type that must react at once
 * tags its result with Candidates::withCacheTags() and invalidates that tag
 * when its data changes.
 *
 * Config, version 1: {"v": 1, "days": 30}. Both keys are optional; an empty
 * config means 30 days. Other keys are rejected, so no setup stores settings
 * a later version could start to interpret.
 */
final class NewArrivalsType implements RecommendationTypeInterface
{
    public const NAME = 'exampleNewArrivals';

    public const CONFIG_VERSION = 1;

    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 365;

    /** Only the first source products are used, so a full cart costs one category lookup. */
    public const MAX_SOURCES = 10;

    /** Error keys are administration snippet keys; their texts live under global.error-codes.<key>. */
    public const ERROR_UNSUPPORTED_VERSION = 'mn-recommendations.types.exampleNewArrivals.errors.unsupportedVersion';

    public const ERROR_INVALID_DAYS = 'mn-recommendations.types.exampleNewArrivals.errors.invalidDays';

    public const ERROR_UNKNOWN_KEY = 'mn-recommendations.types.exampleNewArrivals.errors.unknownKey';

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository sales_channel.product.repository
     */
    public function __construct(private readonly SalesChannelRepository $productRepository)
    {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * The same for every shopper, so pages render it directly and the HTTP cache keeps it.
     */
    public function isShopperSpecific(): bool
    {
        return false;
    }

    /**
     * Needs the current product (or the cart's products): on listings and landing pages it shows nothing.
     */
    public function requiresSourceProduct(): bool
    {
        return true;
    }

    public function isAvailable(SalesChannelContext $context): bool
    {
        return true;
    }

    public function getCandidates(RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): Candidates
    {
        $sourceIds = \array_slice($request->getSourceProductIds(), 0, self::MAX_SOURCES);
        if ($sourceIds === [] || $limit < 1) {
            return Candidates::empty();
        }

        $categoryIds = $this->categoryIds($sourceIds, $context);
        if ($categoryIds === []) {
            return Candidates::empty();
        }

        $criteria = self::criteria($categoryIds, self::days($setup->getConfig()), $limit, new \DateTimeImmutable());

        $ids = [];
        foreach ($this->productRepository->searchIds($criteria, $context)->getIds() as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return new Candidates($ids);
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        if (\array_key_exists('v', $config) && $config['v'] !== self::CONFIG_VERSION) {
            $errors[] = self::ERROR_UNSUPPORTED_VERSION;
        }
        if (\array_key_exists('days', $config)) {
            $days = $config['days'];
            if (!\is_int($days) || $days < 1 || $days > self::MAX_DAYS) {
                $errors[] = self::ERROR_INVALID_DAYS;
            }
        }
        if (array_diff(array_keys($config), ['v', 'days']) !== []) {
            $errors[] = self::ERROR_UNKNOWN_KEY;
        }

        return $errors;
    }

    /**
     * The candidate search: products in one of the categories (or below them),
     * created since $now minus $days, one per variant display group, newest first.
     *
     * @param list<string> $categoryIds
     */
    public static function criteria(array $categoryIds, int $days, int $limit, \DateTimeImmutable $now): Criteria
    {
        $since = $now->sub(new \DateInterval('P' . $days . 'D'));

        $criteria = new Criteria();
        $criteria->setTitle('mn-recommendations-example::new-arrivals');
        $criteria->setLimit($limit);
        // categoriesRo holds each product's categories and their parents, like Shopware's listing filter
        $criteria->addFilter(new EqualsAnyFilter('product.categoriesRo.id', $categoryIds));
        $criteria->addFilter(new RangeFilter('product.createdAt', [
            RangeFilter::GTE => $since->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]));
        // one product per variant display group, like the listing: not several variants of one product
        $criteria->addGroupField(new FieldGrouping('product.displayGroup'));
        $criteria->addFilter(new NotEqualsFilter('product.displayGroup', null));
        $criteria->addSorting(new FieldSorting('product.createdAt', FieldSorting::DESCENDING));
        $criteria->addSorting(new FieldSorting('product.id', FieldSorting::ASCENDING));

        return $criteria;
    }

    /**
     * The configured number of days; the default for an empty or invalid config.
     *
     * @param array<string, mixed>|null $config
     */
    public static function days(?array $config): int
    {
        $days = $config['days'] ?? null;

        return \is_int($days) && $days >= 1 && $days <= self::MAX_DAYS ? $days : self::DEFAULT_DAYS;
    }

    /**
     * The direct categories of the source products (variants inherit their parent's).
     *
     * @param list<string> $sourceIds
     *
     * @return list<string>
     */
    private function categoryIds(array $sourceIds, SalesChannelContext $context): array
    {
        $criteria = new Criteria($sourceIds);
        $criteria->setTitle('mn-recommendations-example::new-arrivals-sources');

        $categoryIds = [];
        foreach ($this->productRepository->search($criteria, $context)->getEntities() as $product) {
            foreach ($product->getCategoryIds() ?? [] as $categoryId) {
                $categoryIds[$categoryId] = true;
            }
        }

        return array_map('strval', array_keys($categoryIds));
    }
}
