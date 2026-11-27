# R4 live repair: the leftover broken placement row (T3)

Test shop: dockware Shopware 6.7.16 (`tier-app`), plugin installed and active at 0.6.0. The row is the leftover `autoRecentlyViewed` placement setting whose setup was deleted before 1.0.0 (active, `setup_id` NULL). Recorded with `mysql` inside the container, under the shop lock, on 2026-11-27.

## Before (11:55:11 UTC)

| Plugin version | id | placement | sales_channel_id | setup_id | active | created_at | updated_at |
|---|---|---|---|---|---|---|---|
| 0.6.0 | 01a21745839b7371a1540c96df3bedb0 | autoRecentlyViewed | 01a1a1791a087006bde663e50af6b0bb | NULL | 1 | 2026-11-27 11:53:32.925 | NULL |

Active rows without a setup in the shop: 1. `Migration1795490000PlacementWithoutSetupInactive` in the `migration` table: 0 rows.

## Steps

1. Sync of the 1.0.0 working tree (`src tests docs examples composer.json phpstan.neon.dist phpunit.xml.dist`, version 1.0.0 in `composer.json`), `chown`, compiled containers and Twig deleted.
2. `bin/console plugin:refresh`: MnRecommendations 0.6.0, upgrade 1.0.0.
3. `bin/console plugin:update MnRecommendations`: `[OK] Updated 1 plugin(s).`
4. `bin/console cache:clear`.

## After (11:55:31 UTC)

| Plugin version | id | placement | sales_channel_id | setup_id | active | created_at | updated_at |
|---|---|---|---|---|---|---|---|
| 1.0.0 | 01a21745839b7371a1540c96df3bedb0 | autoRecentlyViewed | 01a1a1791a087006bde663e50af6b0bb | NULL | 0 | 2026-11-27 11:53:32.925 | 2026-11-27 11:55:24.741 |

Active rows without a setup in the shop: 0. The `migration` table lists `Migration1795490000PlacementWithoutSetupInactive` with `update` = 2026-11-27 12:55:24.742 (container-local time, UTC+1), the same moment as the row's `updated_at`. The row keeps its id, placement, sales channel and `created_at`; only `active` and `updated_at` changed.

Note: `created_at` 11:53:32 shows the row had been written back by a test helper shortly before (the 0.6.0 restore helpers re-created active rows without a setup; T3 fixed `CrossCuttingTestCase::restorePlacementSettings()` and `AutoRecentlyViewedPageTest::restoreSettings()` so they no longer do).

Later state: the repaired row still existed at 12:00:32 UTC (it was the only placement row in the snapshot of the browser check's release run, and a query right after break run 3 listed it with `active` 0). It is not permanent, though. `AutoRecentlyViewedPageTest` keeps the row aside: it deletes it and writes it back with the same id on every run, which gives it a new `created_at` each time (12:06:07 and 12:09:34 in later runs). With T3's fixed `restoreSettings()` it always comes back with `active` 0.
