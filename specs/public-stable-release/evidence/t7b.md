# T7b: CI blockers from the local gate (2026-11-27)

Content: T7's state (`ead6bef` plus T7's files, committed meanwhile as `4f79491`) plus T7b's uncommitted changes: `composer.json` (require-dev `phpstan/phpstan` only), the unit stubs (`tests/Unit/Core/RecommendationServiceTest.php`, `tests/Unit/Core/Double/InMemoryProductRepository.php`, `tests/Unit/Placement/Cart/PlacementPageSubscriberTest.php`, `tests/Unit/Example/ExamplePluginTest.php`), `tests/opensearch/outage-check.sh`, `tests/opensearch/compose.yml`.

Environment: a single throwaway `php:8.2-cli` container (PHP 8.2.36, image default `zend.assertions => 1`) with Composer 2.11.1 copied out of `composer:2`. Extensions `intl gd zip pdo_mysql bcmath` were added with `docker-php-ext-install`. No published ports. The repository was copied in by tar (no `specs/`, `knowledge/`, `vendor/`). The lowest leg ran first and the highest leg second in the same container, with `vendor/` and `composer.lock` deleted in between. The container was removed afterwards. Before the last runs, the SHA-256 of each changed file inside the container matched the working tree.

## Fixes

1. **Lowest PHPStan.** `require-dev` `phpstan/phpstan` went from `^2.1` to `^2.3.2`, the first release with 0 errors on 6.7.14.0 (T7's bisection: 2.1.0 21, 2.1.40 16, 2.2.0 4, 2.3.0/2.3.1 1, 2.3.2 0).
2. **Unit stubs with assertions on.** Core's `EntitySearchResult` constructor asserts `$entity === $entities->first()->getApiAlias()`. Fresh entities get their alias from the class name (`SetupEntity` gives `setup`, `SalesChannelProductEntity` gives `sales_channel_product`). Core's hydrator sets it with `internalSetEntityData()`. The stubs now do the same: setups are stamped with `SetupDefinition::ENTITY_NAME` in the two setup search closures, and products with `product` in `InMemoryProductRepository::product()` and in ExamplePluginTest's product search. `RecommendationServiceTest` and `PlacementPageSubscriberTest` now pass `SetupDefinition::ENTITY_NAME` to `EntitySearchResult` instead of the literal. There is no ini pin in CI or in phpunit.xml.
3. **Generic container default.** `outage-check.sh` now has no `tier-app` default. It exits 2 with a message naming `MN_SHOP_CONTAINER` when the variable is unset, the same as `switch.sh`, and exports the variable for its `switch.sh status` calls. `compose.yml` uses `${MN_SHOP_CONTAINER:?…}`, so compose refuses to interpolate without the variable. `switch.sh` always exports it.

## Runs

| Leg | Installed | PHPStan (`composer phpstan -- --no-progress`) | Unit, `zend.assertions=1` | Unit, `zend.assertions=-1` | Skip check `--min-tests 490` |
|---|---|---|---|---|---|
| `composer update --prefer-lowest` | `shopware/core` v6.7.14.0, PHPStan **2.3.2** | `[OK] No errors` | OK, 504 tests, 2026 assertions | OK, 504 tests | exit 0, 504 tests, 0 skipped |
| `composer update` (highest) | `shopware/core`, `storefront`, `administration`, `elasticsearch` v6.7.16.2, PHPStan 2.3.7, PHPUnit 11.5.58 | `[OK] No errors` | OK, 504 tests, 2026 assertions (also `composer test` with the image default) | OK, 504 tests | exit 0, 504 tests, 0 skipped |

Before the fixes, on the lowest leg: PHPStan 2.1.0 found 23 errors (T7's 21, plus 2 type errors in my first version of the stubs). That first version chained `internalSetEntityData()`, which returns `Entity`, not `static`. I fixed it by calling it on its own line. Unit with `zend.assertions=1`: 31 failures. After the setup stubs were fixed: 22 failures, all from `InMemoryProductRepository`'s products. After that fix: 0.

Not part of the task, but noticed: `composer validate --strict` exits 1 because of the warning "The version field is present". HEAD's `composer.json` behaves the same, and CI doesn't run `validate`.

## Break runs (each fix seen to fail once)

| Break | Result |
|---|---|
| Lowest leg with the constraint `^2.3.1` (`composer update --prefer-lowest`) | PHPStan 2.3.1 installed, 1 error (`src/Core/BoxSettings.php:103`, `$parts` list type). Back to `^2.3.2`: 2.3.2 installed, no errors |
| The `internalSetEntityData` lines removed from `RecommendationServiceTest` and `InMemoryProductRepository` (in the container), `zend.assertions=1` | 26 failures (RecommendationServiceTest 22, PlacementPageSubscriberTest 4), "The entity name must match the entity collection." Restored: OK, 504 tests |
| `outage-check.sh` and `compose.yml` with the old `tier-app` default (scratch copies, no shop touched), `MN_SHOP_CONTAINER` unset | `outage-check.sh bogus` went straight to its usage message (no variable check). `docker-compose config` silently resolved `network_mode: container:tier-app` |
| Fixed files, `MN_SHOP_CONTAINER` unset | `outage-check.sh healthy --out …`: exit 2, "MN_SHOP_CONTAINER is not set: …". `docker-compose -f compose.yml config`: exit 1, "required variable MN_SHOP_CONTAINER is missing a value". With `MN_SHOP_CONTAINER=my-shop`: `network_mode: container:my-shop` |
