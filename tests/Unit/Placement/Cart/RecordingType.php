<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Placement\Cart;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A type returning fixed candidates and recording the requests it was asked with.
 */
class RecordingType implements RecommendationTypeInterface
{
    public const NAME = 'recording';

    /** @var list<RecommendationRequest> */
    public array $requests = [];

    /**
     * @param list<string> $ids
     */
    public function __construct(private readonly array $ids)
    {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function isShopperSpecific(): bool
    {
        return true;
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
        $this->requests[] = $request;

        return new Candidates($this->ids);
    }

    public function validateConfig(array $config): array
    {
        return [];
    }
}
