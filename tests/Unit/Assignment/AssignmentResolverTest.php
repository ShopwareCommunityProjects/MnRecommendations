<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Assignment;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Assignment\EffectiveAssignment;
use Mn\Recommendations\Tests\Unit\Assignment\StaticAssignmentSource as Source;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Precedence of own, parent and category assignments (R13, R14).
 */
class AssignmentResolverTest extends TestCase
{
    public function testCategorySetupAppliesToProductsInTheCategoryAndItsSubcategories(): void
    {
        // R13: S on "Shirts" applies in "Shirts" and in "Shirts > Polo"
        $resolver = new AssignmentResolver(new Source([Source::SHIRTS => [Source::S]]));

        foreach ([Source::SHIRT, Source::POLO_SHIRT] as $productId) {
            $result = $resolver->resolve($productId, $this->context());
            static::assertSame(EffectiveAssignment::SOURCE_CATEGORY, $result->source, $productId);
            static::assertSame([Source::S], $result->setupIds, $productId);
            static::assertSame(Source::SHIRTS, $result->categoryId, $productId);
            static::assertSame('Shirts', $result->categoryName, $productId);
        }
    }

    public function testSubcategorySetupWinsForItsProducts(): void
    {
        // R14: T on "Polo" wins for Polo products; Shirts products keep S
        $resolver = new AssignmentResolver(new Source([Source::SHIRTS => [Source::S], Source::POLO => [Source::T]]));

        $polo = $resolver->resolve(Source::POLO_SHIRT, $this->context());
        static::assertSame([Source::T], $polo->setupIds);
        static::assertSame(Source::POLO, $polo->categoryId);
        static::assertSame('Polo', $polo->categoryName);

        $shirt = $resolver->resolve(Source::SHIRT, $this->context());
        static::assertSame([Source::S], $shirt->setupIds);
        static::assertSame(Source::SHIRTS, $shirt->categoryId);
    }

    public function testOwnSetupReplacesTheCategorySetupCompletely(): void
    {
        // R14: P's own U replaces S, nothing is combined
        $source = new Source([Source::SHIRTS => [Source::S]]);
        $result = (new AssignmentResolver($source))->resolve(Source::OWN, $this->context());

        static::assertSame(EffectiveAssignment::SOURCE_OWN, $result->source);
        static::assertSame([Source::U], $result->setupIds);
        static::assertNull($result->categoryId);
        static::assertSame(0, $source->calls['categoryPath'], 'categories are not looked at when the product has its own setting');
        static::assertSame(0, $source->calls['categoryAssignments']);
    }

    public function testVariantWithoutOwnSettingUsesTheParents(): void
    {
        $result = (new AssignmentResolver(new Source([Source::SHIRTS => [Source::S]])))->resolve(Source::VARIANT, $this->context());

        static::assertSame(EffectiveAssignment::SOURCE_PARENT, $result->source);
        static::assertSame([Source::U], $result->setupIds);
    }

    public function testVariantsOwnSettingWinsOverTheParents(): void
    {
        $result = (new AssignmentResolver(new Source()))->resolve(Source::VARIANT_OWN, $this->context());

        static::assertSame(EffectiveAssignment::SOURCE_OWN, $result->source);
        static::assertSame([Source::T], $result->setupIds);
    }

    public function testVariantWithoutOwnOrParentSettingUsesTheCategory(): void
    {
        $result = (new AssignmentResolver(new Source([Source::SHIRTS => [Source::S]])))->resolve(Source::BARE_VARIANT, $this->context());

        static::assertSame(EffectiveAssignment::SOURCE_CATEGORY, $result->source);
        static::assertSame([Source::S], $result->setupIds);
        static::assertSame(Source::SHIRTS, $result->categoryId);
    }

    public function testNoAssignmentGivesSourceNone(): void
    {
        $resolver = new AssignmentResolver(new Source([Source::SHIRTS => [Source::S]]));

        foreach ([Source::LOOSE, Source::UNKNOWN] as $productId) {
            $result = $resolver->resolve($productId, $this->context());
            static::assertSame(EffectiveAssignment::SOURCE_NONE, $result->source, $productId);
            static::assertTrue($result->isNone());
            static::assertSame([], $result->setupIds);
            static::assertNull($result->categoryId);
        }

        // categories without assignments
        $none = (new AssignmentResolver(new Source()))->resolve(Source::POLO_SHIRT, $this->context());
        static::assertSame(EffectiveAssignment::SOURCE_NONE, $none->source);
    }

    public function testSetupOrderIsKept(): void
    {
        $resolver = new AssignmentResolver(new Source([Source::POLO => [Source::V, Source::T, Source::S]]));

        static::assertSame([Source::V, Source::T, Source::S], $resolver->resolve(Source::POLO_SHIRT, $this->context())->setupIds);
    }

    public function testRootCategoryAppliesToTheWholeTree(): void
    {
        $result = (new AssignmentResolver(new Source([Source::ROOT => [Source::V]])))->resolve(Source::POLO_SHIRT, $this->context());

        static::assertSame([Source::V], $result->setupIds);
        static::assertSame(Source::ROOT, $result->categoryId);
        static::assertSame('Catalogue', $result->categoryName);
    }

    public function testAllAncestorCategoriesAreLoadedInOneQuery(): void
    {
        $source = new Source([Source::ROOT => [Source::V]]);
        (new AssignmentResolver($source))->resolve(Source::POLO_SHIRT, $this->context());

        static::assertSame(1, $source->calls['categoryAssignments']);
        static::assertSame([[Source::ROOT, Source::SHIRTS, Source::POLO]], $source->categoryQueries);
        static::assertSame(1, $source->calls['productAssignments']);
        static::assertSame(1, $source->calls['categoryPath']);
    }

    public function testResultsAreMemoizedUntilReset(): void
    {
        $source = new Source([Source::SHIRTS => [Source::S]]);
        $resolver = new AssignmentResolver($source);

        $first = $resolver->resolve(Source::POLO_SHIRT, $this->context());
        static::assertSame($first, $resolver->resolve(strtoupper(Source::POLO_SHIRT), $this->context()));
        static::assertSame(1, $source->calls['categoryAssignments']);

        // another sales channel resolves again
        $resolver->resolve(Source::POLO_SHIRT, $this->context('0190dddddddddddddddddddddddddd02'));
        static::assertSame(2, $source->calls['categoryAssignments']);

        $resolver->reset();
        $resolver->resolve(Source::POLO_SHIRT, $this->context());
        static::assertSame(3, $source->calls['categoryAssignments']);
    }

    public function testResolveManyEqualsResolvePerId(): void
    {
        $all = [Source::SHIRT, Source::POLO_SHIRT, Source::OWN, Source::PARENT, Source::VARIANT, Source::VARIANT_OWN, Source::BARE_PARENT, Source::BARE_VARIANT, Source::LOOSE, Source::UNKNOWN, 'not-an-id'];
        $assignments = [Source::SHIRTS => [Source::S], Source::POLO => [Source::T, Source::V]];

        $many = (new AssignmentResolver(new Source($assignments)))->resolveMany($all, $this->context());

        $single = new AssignmentResolver(new Source($assignments));
        static::assertSame($all, array_keys($many), 'keyed by id, in the order of the ids');
        foreach ($all as $productId) {
            static::assertEquals($single->resolve($productId, $this->context()), $many[$productId], $productId);
        }
    }

    public function testResolveManyBatchesTheLookups(): void
    {
        $source = new Source([Source::SHIRTS => [Source::S], Source::POLO => [Source::T]]);

        $result = (new AssignmentResolver($source))->resolveMany([Source::OWN, Source::SHIRT, Source::VARIANT, Source::POLO_SHIRT, Source::LOOSE], $this->context());

        static::assertSame(['own', 'category', 'parent', 'category', 'none'], array_map(static fn (EffectiveAssignment $a): string => $a->source, array_values($result)));
        static::assertSame(1, $source->calls['productAssignmentsMany']);
        static::assertSame(1, $source->calls['categoryPaths']);
        static::assertSame(1, $source->calls['categoryAssignments']);
        static::assertSame(0, $source->calls['productAssignments'] + $source->calls['categoryPath'], 'no per-product lookup');
        static::assertSame([
            [Source::OWN, Source::SHIRT, Source::VARIANT, Source::POLO_SHIRT, Source::LOOSE],
            [Source::SHIRT, Source::POLO_SHIRT, Source::LOOSE],
        ], $source->batches, 'categories only for products without product-level assignments');
        static::assertSame([[Source::ROOT, Source::SHIRTS, Source::POLO]], $source->categoryQueries, 'the categories of all paths in one query');
    }

    public function testResolveManySharesTheMemoWithResolve(): void
    {
        $source = new Source([Source::SHIRTS => [Source::S]]);
        $resolver = new AssignmentResolver($source);

        $first = $resolver->resolve(Source::SHIRT, $this->context());
        $many = $resolver->resolveMany([strtoupper(Source::SHIRT), Source::POLO_SHIRT], $this->context());
        static::assertSame([Source::SHIRT, Source::POLO_SHIRT], array_keys($many), 'lowercase keys');
        static::assertSame($first, $many[Source::SHIRT]);
        static::assertSame([[Source::POLO_SHIRT], [Source::POLO_SHIRT]], $source->batches, 'only the product not resolved yet');

        static::assertSame($many[Source::POLO_SHIRT], $resolver->resolve(Source::POLO_SHIRT, $this->context()));
        static::assertSame(1, $source->calls['productAssignments'], 'resolve() uses what resolveMany() found');

        $resolver->resolveMany([Source::SHIRT, Source::POLO_SHIRT], $this->context());
        static::assertSame(1, $source->calls['productAssignmentsMany'], 'everything memoized: no lookup');

        static::assertSame([], $resolver->resolveMany([], $this->context()));
    }

    public function testJsonShape(): void
    {
        static::assertSame(
            ['source' => 'category', 'setupIds' => [Source::S], 'category' => ['id' => Source::SHIRTS, 'name' => 'Shirts']],
            EffectiveAssignment::category([Source::S], Source::SHIRTS, 'Shirts')->jsonSerialize(),
        );
        static::assertSame(
            ['source' => 'own', 'setupIds' => [Source::U], 'category' => null],
            EffectiveAssignment::own([Source::U])->jsonSerialize(),
        );
        static::assertSame(
            ['source' => 'parent', 'setupIds' => [Source::U], 'category' => null],
            EffectiveAssignment::parent([Source::U])->jsonSerialize(),
        );
        static::assertSame(
            ['source' => 'none', 'setupIds' => [], 'category' => null],
            EffectiveAssignment::none()->jsonSerialize(),
        );
    }

    private function context(string $salesChannelId = '0190dddddddddddddddddddddddddd01'): SalesChannelContext
    {
        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn($salesChannelId);
        $context->method('getLanguageId')->willReturn('0190eeeeeeeeeeeeeeeeeeeeeeeeee01');

        return $context;
    }
}
