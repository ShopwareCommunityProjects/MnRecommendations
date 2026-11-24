<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The merchandiser's placement settings per sales channel
 * (mn_recommendation_placement_setting). A placement without a row, without
 * a setup or switched off is inactive, so every placement is off after
 * installation (R19, R29). The same row carries the placement's box settings
 * (FEAT-0002 R4). One query per sales channel and request.
 *
 * @internal
 */
class PlacementSettings implements ResetInterface
{
    /** @var array<string, array<string, array{setupId: ?string, active: bool, boxSettings: ?BoxSettings}>> sales channel id => placement => setting */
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

    /**
     * The merchandiser's box settings for the placement in the sales channel,
     * or null if not customised (or no row). Read with the placement's other
     * settings, so it adds no query.
     */
    public function boxSettings(string $placement, string $salesChannelId): ?BoxSettings
    {
        return ($this->load($salesChannelId)[$placement] ?? null)['boxSettings'] ?? null;
    }

    public function reset(): void
    {
        $this->settings = [];
    }

    /**
     * @return array<string, array{setupId: ?string, active: bool, boxSettings: ?BoxSettings}>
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
            'SELECT placement, LOWER(HEX(setup_id)) AS setup_id, active, box_settings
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
                'boxSettings' => self::decodeBoxSettings($row['box_settings'] ?? null),
            ];
        }

        return $this->settings[$salesChannelId] = $settings;
    }

    private static function decodeBoxSettings(mixed $json): ?BoxSettings
    {
        if (!\is_string($json) || $json === '') {
            return null;
        }
        try {
            return BoxSettings::fromArray(json_decode($json, true, 512, \JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return null;
        }
    }
}
