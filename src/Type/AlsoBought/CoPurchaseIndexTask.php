<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\AlsoBought;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Daily by default: rebuilds the co-purchase pairs of all sales channels
 * (CoPurchaseIndexer). Shop owners can change the interval in the scheduled
 * task (resolved Q5: up to 24 h delay is fine).
 *
 * @internal
 */
class CoPurchaseIndexTask extends ScheduledTask
{
    public const NAME = 'mn_recommendations.co_purchase_index';

    public static function getTaskName(): string
    {
        return self::NAME;
    }

    public static function getDefaultInterval(): int
    {
        return self::DAILY;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
