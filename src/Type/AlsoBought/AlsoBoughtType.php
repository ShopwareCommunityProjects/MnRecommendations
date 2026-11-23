<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\AlsoBought;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Assignment\EffectiveAssignment;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The `alsoBought` type, "customers also bought" (R7, R8): the products
 * ordered together with the source products in the same sales channel in
 * the last 90 days, in at least 3 orders, ranked by the number of shared
 * orders. With several sources (cart), the counts are summed per product
 * over each source's top $limit related products (per-source truncation
 * before summing: a product just outside one source's top list doesn't add
 * that source's count).
 * The pairs come from the precomputed table (CoPurchaseIndexer).
 *
 * If fewer products qualify than asked for, the rest is filled from the
 * rule-based setup that applies to the source: the first active `ruleBased`
 * setup among the source's effective assignments (AssignmentResolver). Without
 * one, only the qualifying products are returned. Sources sharing a fallback
 * setup are searched together; different fallback setups follow in the order
 * of the sources.
 *
 * The setup has no config of its own ({"v": 1} or none).
 *
 * @internal
 */
class AlsoBoughtType implements RecommendationTypeInterface
{
    public const NAME = 'alsoBought';

    /** Only the first sources are used, so a large cart costs a bounded number of lookups (R28). */
    public const MAX_SOURCES = 10;

    /**
     * @param \Closure(): TypeRegistry $types lazy: the registry contains this type
     */
    public function __construct(
        private readonly CoPurchaseSource $source,
        private readonly AssignmentResolver $assignments,
        private readonly SetupLoader $setupLoader,
        private readonly \Closure $types,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function isShopperSpecific(): bool
    {
        return false;
    }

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

        $counts = [];
        $related = $this->source->related($context->getSalesChannelId(), $sourceIds, CoPurchaseIndexer::MIN_ORDER_COUNT, $limit);
        foreach ($related as $products) {
            foreach ($products as $productId => $count) {
                $productId = strtolower((string) $productId);
                $counts[$productId] = ($counts[$productId] ?? 0) + $count;
            }
        }
        $ids = self::rank($counts);
        $ids = \array_slice($ids, 0, $limit);
        $scores = array_map('floatval', array_intersect_key($counts, array_flip($ids)));

        $tags = [RecommendationCacheInvalidator::CO_PURCHASE_TAG];
        if (\count($ids) < $limit) {
            [$ids, $fallbackTags] = $this->fillFromRuleBased($ids, $request, $sourceIds, $limit, $context);
            $tags = [...$tags, ...$fallbackTags];
        }

        return (new Candidates($ids, $scores))->withCacheTags(...$tags);
    }

    public function validateConfig(array $config): array
    {
        return [];
    }

    /**
     * Product ids by count, highest first; ties by id, so the order is stable.
     *
     * @param array<string, int> $counts
     *
     * @return list<string>
     */
    public static function rank(array $counts): array
    {
        $ids = array_map('strval', array_keys($counts));
        usort($ids, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return $ids;
    }

    /**
     * Appends the rule-based fallback (R8) to the co-purchase ids, up to $limit, without duplicates.
     *
     * @param list<string> $ids
     * @param list<string> $sourceIds
     *
     * @return array{list<string>, list<string>} the ids and the cache tags the result depends on
     */
    private function fillFromRuleBased(array $ids, RecommendationRequest $request, array $sourceIds, int $limit, SalesChannelContext $context): array
    {
        // the fallback changes with any assignment and with the setups it considers
        $tags = [RecommendationCacheInvalidator::ASSIGNMENTS_TAG];

        $ruleBased = ($this->types)()->get(RuleBasedType::NAME);
        if ($ruleBased === null || !$ruleBased->isAvailable($context)) {
            return [$ids, $tags];
        }

        // one batched assignment lookup and one setup load for all sources (R28)
        $assignments = $this->assignments->resolveMany($sourceIds, $context);
        $allSetupIds = [];
        foreach ($assignments as $assignment) {
            foreach ($assignment->setupIds as $setupId) {
                $allSetupIds[] = $setupId;
            }
        }
        $setups = $this->setupLoader->loadMany($allSetupIds, $context);

        /** @var array<string, array{setup: SetupEntity, sources: list<string>}> $groups */
        $groups = [];
        foreach ($sourceIds as $sourceId) {
            $setupIds = ($assignments[strtolower($sourceId)] ?? EffectiveAssignment::none())->setupIds;
            foreach ($setupIds as $setupId) {
                $tags[] = RecommendationCacheInvalidator::setupTag($setupId);
            }
            foreach ($setupIds as $setupId) {
                $setup = $setups->get(strtolower($setupId));
                if ($setup !== null && $setup->getActive() && $setup->getType() === RuleBasedType::NAME) {
                    $groups[$setup->getId()]['setup'] = $setup;
                    $groups[$setup->getId()]['sources'][] = $sourceId;
                    break;
                }
            }
        }

        $taken = array_fill_keys($ids, true);
        foreach ($groups as $group) {
            if (\count($taken) >= $limit) {
                break;
            }
            $candidates = $ruleBased->getCandidates($request->withSourceProductIds($group['sources']), $group['setup'], $limit, $context);
            $tags = [...$tags, ...$candidates->getCacheTags()];
            foreach ($candidates->getIds() as $id) {
                if (\count($taken) >= $limit) {
                    break;
                }
                $taken[$id] = true;
            }
        }

        return [array_map('strval', array_keys($taken)), array_values(array_unique($tags))];
    }
}
