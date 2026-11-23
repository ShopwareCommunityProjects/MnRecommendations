<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Assignment;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Assignment inheritance against the catalogue of tests/ci/seed/assignment.php:
 * the resolver and the effective-assignment admin endpoint give the same result.
 */
class EffectiveAssignmentTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{string, string, string|null, string|null}>
     */
    public static function cases(): iterable
    {
        // product, source, setup, category
        yield 'R13: product in Shirts uses S' => ['SHIRT', 'category', 'S', 'SHIRTS'];
        yield 'R13: product in a subcategory of Shirts uses S' => ['HENLEY', 'category', 'S', 'SHIRTS'];
        yield 'R14: T on Polo wins for Polo products' => ['POLO', 'category', 'T', 'POLO'];
        yield 'R14: own U replaces S' => ['OWN', 'own', 'U', null];
        yield 'variant without own setting uses its parent' => ['VARIANT', 'parent', 'U', null];
        yield 'main category for the channel wins over the SEO choice' => ['MAIN', 'category', 'S', 'SHIRTS'];
        yield 'no assignment' => ['LOOSE', 'none', null, null];
    }

    #[DataProvider('cases')]
    public function testEndpointAndResolverAgree(string $product, string $source, ?string $setup, ?string $category): void
    {
        $productId = self::seeded('PRODUCT_' . $product);
        $expected = [
            'productId' => $productId,
            'salesChannelId' => static::salesChannelId(),
            'source' => $source,
            'setupIds' => $setup === null ? [] : [self::seeded('SETUP_' . $setup)],
            'category' => $category === null ? null : ['id' => self::seeded('CATEGORY_' . $category), 'name' => 'MN-REC ' . ucfirst(strtolower($category))],
        ];

        $response = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $productId . '?salesChannelId=' . static::salesChannelId()));
        static::assertSame($expected, $response);

        // Without a sales channel, the first channel the product is visible in (the seeded products are visible in the base channel only)
        $default = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $productId));
        static::assertSame($expected, $default);

        $resolver = static::service(AssignmentResolver::class);
        $resolver->reset();
        $resolved = $resolver->resolve($productId, $this->salesChannelContext());
        static::assertSame($source, $resolved->source);
        static::assertSame($expected['setupIds'], $resolved->setupIds);
        static::assertSame($expected['category'], $resolved->jsonSerialize()['category']);
    }

    public function testWithoutMainCategoryShopwaresSeoCategoryIsUsed(): void
    {
        // MAIN is in Shirts and Polo; the SEO choice prefers the deeper Polo.
        $productId = self::seeded('PRODUCT_MAIN');
        $rows = static::connection()->fetchAllAssociative('SELECT * FROM main_category WHERE product_id = :id', ['id' => Uuid::fromHexToBytes($productId)]);
        static::assertNotSame([], $rows);
        static::connection()->executeStatement('DELETE FROM main_category WHERE product_id = :id', ['id' => Uuid::fromHexToBytes($productId)]);
        // in-process requests share the kernel: drop what an earlier test memoized for MAIN
        static::service(AssignmentResolver::class)->reset();

        try {
            $response = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $productId . '?salesChannelId=' . static::salesChannelId()));
            static::assertSame('category', $response['source']);
            static::assertSame([self::seeded('SETUP_T')], $response['setupIds']);
            static::assertSame(['id' => self::seeded('CATEGORY_POLO'), 'name' => 'MN-REC Polo'], $response['category']);
        } finally {
            foreach ($rows as $row) {
                static::connection()->insert('main_category', $row);
            }
            // and drop the Polo result memoized for MAIN, so later tests see the main category again
            static::service(AssignmentResolver::class)->reset();
        }
    }

    public function testInvalidAndUnknownIds(): void
    {
        static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/not-an-id'), 400);
        static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . Uuid::randomHex()), 404);
        $productId = self::seeded('PRODUCT_SHIRT');
        static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $productId . '?salesChannelId=nope'), 400);
        static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $productId . '?salesChannelId=' . Uuid::randomHex()), 404);
    }

    private static function seeded(string $name): string
    {
        $id = getenv('MN_RECOMMENDATIONS_ASSIGNMENT_' . $name . '_ID');
        if (!\is_string($id) || $id === '') {
            static::markTestSkipped('Run tests/ci/seed.php and export its variables to run the assignment tests.');
        }

        return $id;
    }
}
