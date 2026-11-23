<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Effective-assignment endpoint edge cases (R15): products the admin shows that
 * are visible in no sales channel, and ids in uppercase.
 */
class EffectiveAssignmentEdgeCasesTest extends StorefrontTestCase
{
    public function testAProductVisibleNowhereShowsItsOwnAndItsParentsSetups(): void
    {
        $setupId = $this->createSetup([], null, RuleBasedType::NAME);
        $parentId = $this->createProduct(['visibilities' => []]);
        $this->create('mn_recommendation_product_assignment', ['productId' => $parentId, 'setupId' => $setupId, 'position' => 0]);
        $variantId = $this->createProduct(['parentId' => $parentId, 'visibilities' => []]);

        $own = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $parentId));
        static::assertSame('own', $own['source']);
        static::assertSame([$setupId], $own['setupIds']);
        static::assertIsString($own['salesChannelId'], 'resolved in a fallback channel');

        $parent = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $variantId));
        static::assertSame('parent', $parent['source']);
        static::assertSame([$setupId], $parent['setupIds']);

        // the same in a channel the product isn't visible in
        $inChannel = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . $parentId . '?salesChannelId=' . static::salesChannelId()));
        static::assertSame('own', $inChannel['source']);
    }

    public function testUppercaseIdsAreAccepted(): void
    {
        $setupId = $this->createSetup([], null, RuleBasedType::NAME);
        $productId = $this->createProduct();
        $this->create('mn_recommendation_product_assignment', ['productId' => $productId, 'setupId' => $setupId, 'position' => 0]);

        $response = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . strtoupper($productId) . '?salesChannelId=' . strtoupper(static::salesChannelId())));

        static::assertSame($productId, $response['productId']);
        static::assertSame(static::salesChannelId(), $response['salesChannelId']);
        static::assertSame('own', $response['source']);
        static::assertSame([$setupId], $response['setupIds']);

        static::json(static::adminApi('GET', '/api/_action/mn-recommendations/effective-assignment/' . strtoupper(Uuid::randomHex())), 404);
    }
}
