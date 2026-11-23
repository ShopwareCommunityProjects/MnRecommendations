<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Assignment;

use Mn\Recommendations\Assignment\AssignmentSource;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Catalogue for the tests:
 *
 *   ROOT ── SHIRTS ── POLO
 *
 *   SHIRT         in SHIRTS
 *   POLO_SHIRT    in POLO
 *   OWN           in SHIRTS, own [U]
 *   PARENT        in SHIRTS, own [U]
 *   VARIANT       variant of PARENT, nothing own
 *   VARIANT_OWN   variant of PARENT, own [T]
 *   BARE_PARENT   in POLO, nothing own
 *   BARE_VARIANT  variant of BARE_PARENT, nothing own (inherits POLO)
 *   LOOSE         no category in the channel
 *
 * Category assignments are given per test. Every call is counted.
 */
final class StaticAssignmentSource implements AssignmentSource
{
    public const ROOT = '0190aaaaaaaaaaaaaaaaaaaaaaaaaa00';
    public const SHIRTS = '0190aaaaaaaaaaaaaaaaaaaaaaaaaa01';
    public const POLO = '0190aaaaaaaaaaaaaaaaaaaaaaaaaa02';

    public const SHIRT = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb01';
    public const POLO_SHIRT = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb02';
    public const OWN = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb03';
    public const PARENT = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb04';
    public const VARIANT = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb05';
    public const VARIANT_OWN = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb06';
    public const BARE_PARENT = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb07';
    public const BARE_VARIANT = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb08';
    public const LOOSE = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb09';
    public const UNKNOWN = '0190bbbbbbbbbbbbbbbbbbbbbbbbbbff';

    public const S = '0190cccccccccccccccccccccccccc01';
    public const T = '0190cccccccccccccccccccccccccc02';
    public const U = '0190cccccccccccccccccccccccccc03';
    public const V = '0190cccccccccccccccccccccccccc04';

    /**
     * @var array<string, int> method name => number of calls
     */
    public array $calls = ['productAssignments' => 0, 'productAssignmentsMany' => 0, 'categoryPath' => 0, 'categoryPaths' => 0, 'categoryAssignments' => 0];

    /**
     * @var list<list<string>> the product ids of each productAssignmentsMany() and categoryPaths() call
     */
    public array $batches = [];

    /**
     * @var list<list<string>> the category ids of each categoryAssignments() call
     */
    public array $categoryQueries = [];

    /**
     * @param array<string, list<string>> $categoryAssignments category id => setup ids
     */
    public function __construct(private readonly array $categoryAssignments = [])
    {
    }

    public function productAssignments(string $productId): ?array
    {
        ++$this->calls['productAssignments'];

        return $this->product($productId);
    }

    /**
     * @return array{parentId: string|null, own: list<string>, parent: list<string>}|null
     */
    private function product(string $productId): ?array
    {
        return match ($productId) {
            self::SHIRT, self::POLO_SHIRT, self::BARE_PARENT, self::LOOSE => ['parentId' => null, 'own' => [], 'parent' => []],
            self::OWN, self::PARENT => ['parentId' => null, 'own' => [self::U], 'parent' => []],
            self::VARIANT => ['parentId' => self::PARENT, 'own' => [], 'parent' => [self::U]],
            self::VARIANT_OWN => ['parentId' => self::PARENT, 'own' => [self::T], 'parent' => [self::U]],
            self::BARE_VARIANT => ['parentId' => self::BARE_PARENT, 'own' => [], 'parent' => []],
            default => null,
        };
    }

    public function productAssignmentsMany(array $productIds): array
    {
        ++$this->calls['productAssignmentsMany'];
        $this->batches[] = $productIds;

        return array_filter(array_combine($productIds, array_map($this->product(...), $productIds)), static fn (?array $product): bool => $product !== null);
    }

    public function categoryPath(string $productId, SalesChannelContext $context): array
    {
        ++$this->calls['categoryPath'];

        return $this->path($productId);
    }

    public function categoryPaths(array $productIds, SalesChannelContext $context): array
    {
        ++$this->calls['categoryPaths'];
        $this->batches[] = $productIds;

        return array_filter(array_combine($productIds, array_map($this->path(...), $productIds)), static fn (array $path): bool => $path !== []);
    }

    /**
     * @return array<string, string|null>
     */
    private function path(string $productId): array
    {
        $shirts = [self::ROOT => 'Catalogue', self::SHIRTS => 'Shirts'];

        return match ($productId) {
            self::SHIRT, self::OWN, self::PARENT, self::VARIANT, self::VARIANT_OWN => $shirts,
            self::POLO_SHIRT, self::BARE_PARENT, self::BARE_VARIANT => $shirts + [self::POLO => 'Polo'],
            default => [],
        };
    }

    public function categoryAssignments(array $categoryIds): array
    {
        ++$this->calls['categoryAssignments'];
        $this->categoryQueries[] = $categoryIds;

        return array_intersect_key($this->categoryAssignments, array_flip($categoryIds));
    }
}
