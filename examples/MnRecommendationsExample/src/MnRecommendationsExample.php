<?php declare(strict_types=1);

namespace Mn\RecommendationsExample;

use Shopware\Core\Framework\Plugin;

/**
 * Example project plugin for Recommendations. It has no data of its own: the
 * merchandiser's setups and placement settings belong to the main plugin.
 * Setups of the type exampleNewArrivals stay in the database when this plugin
 * is removed and then show nothing.
 */
class MnRecommendationsExample extends Plugin
{
}
