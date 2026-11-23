<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\AlsoBought;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Stands in for `ruleBased`: returns fixed ids per setup and records each call.
 */
final class RecordingRuleBasedType implements RecommendationTypeInterface
{
    /** @var list<array{setupId: string, sourceIds: list<string>, limit: int}> */
    public array $calls = [];

    /**
     * @param array<string, list<string>> $ids setup id => candidate ids
     */
    public function __construct(private readonly array $ids = [], private readonly bool $available = true)
    {
    }

    public function getName(): string
    {
        return 'ruleBased';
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
        return $this->available;
    }

    public function getCandidates(RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): Candidates
    {
        $this->calls[] = ['setupId' => $setup->getId(), 'sourceIds' => $request->getSourceProductIds(), 'limit' => $limit];

        return (new Candidates($this->ids[$setup->getId()] ?? []))->withCacheTags('rule-based-tag');
    }

    public function validateConfig(array $config): array
    {
        return [];
    }
}
