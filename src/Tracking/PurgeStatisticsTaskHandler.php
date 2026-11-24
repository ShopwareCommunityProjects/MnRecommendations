<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes rows of mn_recommendation_daily_stat whose day lies more than 13
 * calendar months (UTC) before today, in batches of 10,000 so no long lock
 * is held (R13). mn_recommendation_order_line_origin is never touched (R12).
 *
 * @internal
 */
#[AsMessageHandler(handles: PurgeStatisticsTask::class)]
final class PurgeStatisticsTaskHandler extends ScheduledTaskHandler
{
    public const BATCH_SIZE = 10_000;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly Connection $connection,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $this->purge(new \DateTimeImmutable('today', new \DateTimeZone('UTC')));
    }

    /**
     * @return int the number of deleted rows
     */
    public function purge(\DateTimeImmutable $today): int
    {
        $cutoff = TrackingConventions::retentionCutoff($today);

        $deleted = 0;
        do {
            $batch = (int) $this->connection->executeStatement(
                'DELETE FROM `' . TrackingConventions::TABLE_DAILY_STAT . '` WHERE `day` < :cutoff LIMIT ' . self::BATCH_SIZE,
                ['cutoff' => $cutoff],
            );
            $deleted += $batch;
        } while ($batch === self::BATCH_SIZE);

        return $deleted;
    }
}
