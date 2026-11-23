<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * Daily: deletes customers' recently viewed entries older than 30 days (R3).
 *
 * @internal
 */
class PurgeRecentlyViewedTask extends ScheduledTask
{
    public const NAME = 'mn_recommendations.purge_recently_viewed';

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
