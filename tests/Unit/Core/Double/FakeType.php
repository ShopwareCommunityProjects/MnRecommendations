<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Double;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A type returning fixed candidates and recording the limit it was asked for.
 */
class FakeType implements RecommendationTypeInterface
{
    /** @var list<int> */
    public array $limits = [];

    /**
     * @param list<string> $ids
     */
    public function __construct(
        private readonly string $name,
        private readonly array $ids = [],
        private readonly bool $shopperSpecific = false,
        private readonly bool $requiresSource = false,
        private readonly bool $available = true,
        private readonly ?Candidates $candidates = null,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isShopperSpecific(): bool
    {
        return $this->shopperSpecific;
    }

    public function requiresSourceProduct(): bool
    {
        return $this->requiresSource;
    }

    public function isAvailable(SalesChannelContext $context): bool
    {
        return $this->available;
    }

    public function getCandidates(RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): Candidates
    {
        $this->limits[] = $limit;

        return $this->candidates ?? new Candidates($this->ids);
    }

    public function validateConfig(array $config): array
    {
        return [];
    }
}
