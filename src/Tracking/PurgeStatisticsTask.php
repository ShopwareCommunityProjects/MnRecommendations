<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Daily: deletes daily totals older than 13 calendar months (R13). The
 * origins of order lines are kept as long as the order (R12).
 *
 * @internal
 */
class PurgeStatisticsTask extends ScheduledTask
{
    public const NAME = 'mn_recommendations.purge_statistics';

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
