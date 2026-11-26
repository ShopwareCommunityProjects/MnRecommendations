<?php declare(strict_types=1);

namespace Mn\Recommendations;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;

/**
 * Plugin class. Uninstalling without "keep user data" drops all plugin tables.
 */
class MnRecommendations extends Plugin
{
    /**
     * Children before parents, so the foreign keys never block a drop.
     */
    public const TABLES = [
        'mn_recommendation_order_line_origin',
        'mn_recommendation_daily_stat',
        'mn_recommendation_monthly_rollup',
        'mn_recommendation_monthly_stat',
        'mn_recommendation_co_purchase',
        'mn_recommendation_recently_viewed',
        'mn_recommendation_api_session',
        'mn_recommendation_placement_setting',
        'mn_recommendation_category_assignment',
        'mn_recommendation_product_assignment',
        'mn_recommendation_setup_translation',
        'mn_recommendation_setup',
    ];

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $connection = $this->container?->get(Connection::class);
        if (!$connection instanceof Connection) {
            return;
        }

        foreach (self::TABLES as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
