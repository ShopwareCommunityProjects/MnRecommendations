<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Struct;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Shopware\Core\Framework\Struct\Struct;

/**
 * The consent statement of the context token (`mn_recommendations_consent`,
 * R10). Without a statement both are false.
 *
 * @internal
 */
final class ConsentStruct extends Struct
{
    public function __construct(
        protected bool $recentlyViewed,
        protected bool $statistics,
    ) {
    }

    public function isRecentlyViewed(): bool
    {
        return $this->recentlyViewed;
    }

    public function isStatistics(): bool
    {
        return $this->statistics;
    }

    public function getApiAlias(): string
    {
        return StoreApiConventions::ALIAS_CONSENT;
    }
}
