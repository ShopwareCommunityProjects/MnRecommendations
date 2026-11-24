<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The setting "Count recommendation statistics" (R24): the sales channel's
 * value, else the value for all sales channels, else off. It gates the
 * tracking mount, the consent entry, the counting endpoint and the order
 * attribution.
 *
 * @internal
 */
class TrackingSwitch
{
    public function __construct(private readonly SystemConfigService $systemConfig)
    {
    }

    public function isEnabled(?string $salesChannelId): bool
    {
        // SystemConfigService falls back from the sales channel's value to the global one
        return $this->systemConfig->getBool(TrackingConventions::CONFIG_KEY, $salesChannelId);
    }
}
