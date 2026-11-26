<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Entity;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Mn\Recommendations\Migration\Migration1795420000RecommendationTables;
use Mn\Recommendations\Migration\Migration1795430000PlacementBoxSettings;
use Mn\Recommendations\Migration\Migration1795450000TrackingTables;
use Mn\Recommendations\Migration\Migration1795470000MonthlyStatistics;
use Mn\Recommendations\Migration\Migration1795480000StoreApiSession;
use Mn\Recommendations\MnRecommendations;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Symfony\Component\DependencyInjection\Container;

/**
 * The migration creates every plugin table; uninstalling drops them unless user data is kept.
 */
class TablesTest extends TestCase
{
    public function testMigrationCreatesEveryTableTheDefinitionsAndStoresUse(): void
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });

        (new Migration1795420000RecommendationTables())->update($connection);
        (new Migration1795450000TrackingTables())->update($connection);
        (new Migration1795470000MonthlyStatistics())->update($connection);
        (new Migration1795480000StoreApiSession())->update($connection);

        $created = [];
        foreach ($statements as $sql) {
            static::assertSame(1, preg_match('/^\s*CREATE TABLE IF NOT EXISTS `(\w+)`/', $sql, $match), $sql);
            $created[] = $match[1] ?? '';
            static::assertStringContainsString('COLLATE=utf8mb4_unicode_ci', $sql);
        }

        $expected = MnRecommendations::TABLES;
        sort($expected);
        sort($created);
        static::assertSame($expected, $created);

        foreach ([SetupDefinition::ENTITY_NAME, SetupTranslationDefinition::ENTITY_NAME, ProductAssignmentDefinition::ENTITY_NAME, CategoryAssignmentDefinition::ENTITY_NAME, PlacementSettingDefinition::ENTITY_NAME] as $entity) {
            static::assertContains($entity, $created);
        }
    }

    public function testBoxSettingsMigrationAddsANullableJsonColumn(): void
    {
        $migration = new Migration1795430000PlacementBoxSettings();
        static::assertGreaterThan((new Migration1795420000RecommendationTables())->getCreationTimestamp(), $migration->getCreationTimestamp());

        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('fetchOne')
            ->with(static::stringContains('information_schema.COLUMNS'), ['table' => 'mn_recommendation_placement_setting', 'column' => 'box_settings'])
            ->willReturn(false);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });

        $migration->update($connection);
        $migration->updateDestructive($connection);

        static::assertCount(1, $statements);
        $sql = (string) preg_replace('/\s+/', ' ', $statements[0]);
        static::assertStringContainsString('ALTER TABLE `mn_recommendation_placement_setting`', $sql);
        // NULL without a default: existing rows read as "not customised" (R5)
        static::assertStringContainsString('ADD COLUMN `box_settings` JSON NULL', $sql);
        static::assertStringNotContainsStringIgnoringCase('DEFAULT', $sql);
        static::assertStringContainsString('CHECK (JSON_VALID(`box_settings`))', $sql);
        static::assertDoesNotMatchRegularExpression('/\b(DROP|UPDATE|DELETE)\b/i', $sql, 'nothing destructive');
    }

    public function testBoxSettingsMigrationRunsAgainWithoutChanges(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn('1');
        $connection->expects(static::never())->method('executeStatement');

        (new Migration1795430000PlacementBoxSettings())->update($connection);
    }

    public function testUninstallDropsAllTablesChildrenFirst(): void
    {
        $dropped = $this->uninstall(keepUserData: false);

        static::assertSame(array_map(static fn (string $table): string => 'DROP TABLE IF EXISTS `' . $table . '`', MnRecommendations::TABLES), $dropped);
        // A table is dropped only after every table referencing it.
        $order = array_flip(MnRecommendations::TABLES);
        static::assertLessThan($order['mn_recommendation_setup'], $order['mn_recommendation_setup_translation']);
        static::assertLessThan($order['mn_recommendation_setup'], $order['mn_recommendation_product_assignment']);
        static::assertLessThan($order['mn_recommendation_setup'], $order['mn_recommendation_category_assignment']);
        static::assertLessThan($order['mn_recommendation_setup'], $order['mn_recommendation_placement_setting']);
        // the tracking tables reference no plugin table and come first (FEAT-0004)
        static::assertSame(['mn_recommendation_order_line_origin', 'mn_recommendation_daily_stat'], \array_slice(MnRecommendations::TABLES, 0, 2));
    }

    public function testUninstallKeepingUserDataKeepsTheTables(): void
    {
        static::assertSame([], $this->uninstall(keepUserData: true));
    }

    /**
     * @return list<string> the executed statements
     */
    private function uninstall(bool $keepUserData): array
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });
        $container = new Container();
        $container->set(Connection::class, $connection);

        $plugin = new MnRecommendations(true, \dirname(__DIR__, 3));
        $plugin->setContainer($container);
        $plugin->uninstall(new UninstallContext(
            $plugin,
            Context::createDefaultContext(),
            '6.7.16.0',
            '0.1.0',
            $this->createMock(MigrationCollection::class),
            $keepUserData,
        ));

        return $statements;
    }
}
