<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The merchandiser's placement settings per sales channel
 * (mn_recommendation_placement_setting). A placement without a row, without
 * a setup or switched off is inactive, so every placement is off after
 * installation (R19, R29). One query per sales channel and request.
 *
 * @internal
 */
class PlacementSettings implements ResetInterface
{
    /** @var array<string, array<string, array{setupId: ?string, active: bool}>> sales channel id => placement => setting */
    private array $settings = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function isActive(string $placement, string $salesChannelId): bool
    {
        return $this->activeSetupId($placement, $salesChannelId) !== null;
    }

    /**
     * The setup to show in the placement, or null if the placement is inactive in the sales channel.
     */
    public function activeSetupId(string $placement, string $salesChannelId): ?string
    {
        $setting = $this->load($salesChannelId)[$placement] ?? null;
        if ($setting === null || !$setting['active']) {
            return null;
        }

        return $setting['setupId'];
    }

    public function reset(): void
    {
        $this->settings = [];
    }

    /**
     * @return array<string, array{setupId: ?string, active: bool}>
     */
    private function load(string $salesChannelId): array
    {
        $salesChannelId = strtolower($salesChannelId);
        if (isset($this->settings[$salesChannelId])) {
            return $this->settings[$salesChannelId];
        }
        if (!Uuid::isValid($salesChannelId)) {
            return $this->settings[$salesChannelId] = [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT placement, LOWER(HEX(setup_id)) AS setup_id, active
             FROM mn_recommendation_placement_setting
             WHERE sales_channel_id = :salesChannelId',
            ['salesChannelId' => Uuid::fromHexToBytes($salesChannelId)],
        );

        $settings = [];
        foreach ($rows as $row) {
            $setupId = $row['setup_id'] ?? null;
            $settings[(string) $row['placement']] = [
                'setupId' => \is_string($setupId) && $setupId !== '' ? $setupId : null,
                'active' => (bool) $row['active'],
            ];
        }

        return $this->settings[$salesChannelId] = $settings;
    }
}
