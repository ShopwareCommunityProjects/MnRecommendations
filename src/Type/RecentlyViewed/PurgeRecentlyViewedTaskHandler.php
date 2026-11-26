<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Daily purge of everything shaped like recently viewed: customers' entries
 * older than 30 days, and Store API sessions not updated for 30 days (24 hours
 * for sessions without consent).
 *
 * The argument $sessionStore is wired in services/store-api.php.
 *
 * @internal
 */
#[AsMessageHandler(handles: PurgeRecentlyViewedTask::class)]
final class PurgeRecentlyViewedTaskHandler extends ScheduledTaskHandler
{
    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly RecentlyViewedHistory $history,
        private readonly ApiSessionStore $sessionStore,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $this->history->purge();
        $this->sessionStore->purge();
    }
}
