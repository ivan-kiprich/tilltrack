# Business Analysis: Phase 1.7 – Settings Storage

> Written by the orchestrator from the business-analyst report (the agent has no Write tool).

## Executive summary

This phase sets up persistent, Owner-editable shop settings with `spatie/laravel-settings`. It creates `App\Settings\ShopSettings` (shop name, currency, timezone and global low-stock threshold) and seeds default values. The product low-stock logic stops reading the temporary `app.low_stock_threshold` config key, so settings become the single source of truth. The work covers storage and wiring only. Later phases build on it: 2.5 (panel brand and money formatting), 2.8 (`ManageShop` settings page and display timezone) and 2.9 (shared Inertia props).

## Orchestrator decisions on open questions (defaults taken; no user blocker)

- **OQ-1 `shop_name` default:** `config('app.name')`, the value at migration time.
- **OQ-2 Currency:** store only the ISO code (`USD`). The symbol and format come from the code and locale in Phase 2.5/2.8.
- **OQ-3 Plugin version:** keep `filament/filament` at v4.13.4. Do **not** use `-W` and do not upgrade Filament. The plugin resolves to the matching v4.13.4.
- **OQ-4 and OQ-5 (activity log for settings; env-driven timezone):** out of scope.

## Sources

- S1 `docs/plans/phase-1-7-settings/_brief.md`: implement Phase 1.7, no commit.
- S2 `docs/project-phases.md`:
    - L22: Settings decision, packages approved
    - L50: `settings` table name reserved
    - L112, L121-125: threshold semantics and the temporary config seam
    - L233-237: Phase 1.7
    - L251-252: Phase 1 tests
    - L306, L310, L342-350, L353: consumers in later phases
- S3 `docs/user-stories.md`: US-5.1 (L385-396), US-7.1 (L488-500).
- S4 Codebase on branch `phase-1-6-sales`.
- S5 Packagist and GitHub metadata (checked 2026-10-27).

## Codebase findings

| Item                                                                                                                 | State                                                                       | Location                                      |
| -------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------- | --------------------------------------------- |
| `Product::globalLowStockThreshold()` reads `config()->integer('app.low_stock_threshold', 5)`. It is the only reader. | Rewire                                                                      | `app/Models/Product.php:125-134`              |
| `effectiveLowStockThreshold()`, `isLowStock()` and the `lowStock()` scope all call `globalLowStockThreshold()`       | Keep; they inherit the new source                                           | `app/Models/Product.php:139-175`              |
| `'low_stock_threshold' => 5` and its comment block                                                                   | Remove                                                                      | `config/app.php:128-139`                      |
| `'timezone' => 'UTC'` (hardcoded)                                                                                    | Becomes the ShopSettings default, read when the migration runs              | `config/app.php:70`                           |
| Tests that set the config key: L198 (asserts the default 5), L203, L216, L253, L265 (dataset)                        | Rewrite                                                                     | `tests/Feature/Models/ProductTest.php`        |
| `ProductFactory::withThreshold()`                                                                                    | Unaffected                                                                  | `database/factories/ProductFactory.php:34,61` |
| `app/Settings`, `database/settings`, `config/settings.php`, `settings` table                                         | Absent; no duplication                                                      | —                                             |
| `.ai/rules`                                                                                                          | Not present                                                                 | —                                             |
| `laravel/framework`                                                                                                  | v13.33.0                                                                    |                                               |
| `filament/filament`                                                                                                  | v4.13.4                                                                     |                                               |
| Composer `post-autoload-dump`                                                                                        | Runs `filament:upgrade`                                                     | `composer.json:111-115`                       |
| PHPStan level 7                                                                                                      | Covers `app/`, `config/` and `database/`                                    | `phpstan.neon`                                |
| Feature tests                                                                                                        | `RefreshDatabase` on in-memory SQLite. Unit tests (Enums, Money) use no DB. | `tests/Pest.php`, `phpunit.xml`               |

**Patterns to follow:**

- `declare(strict_types=1)`, `final class` and full PHPDoc. No inline comments.
- Pest tests go under `tests/Feature/...`.
- Run `vendor/bin/pint --dirty --format agent`.
- Run PHP as `/usr/bin/php8.5` with `XDEBUG_MODE=off`, as in the earlier phases.

## Functional requirements

1. **FR-1 Packages (S2 L22, L234):**
    - Install `spatie/laravel-settings` and `filament/spatie-laravel-settings-plugin:^4.0`.
    - Publish and run the `settings` table migration. Publishing the config is optional.
    - Do not upgrade Filament.
2. **FR-2 `App\Settings\ShopSettings`:** typed properties `shop_name` (string), `currency` (ISO 4217 string), `timezone` (IANA string) and `low_stock_threshold` (int). Group `shop`.
3. **FR-3 Defaults migration:**
    - File: `database/settings/{timestamp}_create_shop_settings.php`.
    - Defaults: `shop_name=config('app.name')`, `currency='USD'`, `timezone=config('app.timezone')`, `low_stock_threshold=5`.
    - It must run with `php artisan migrate` and under `RefreshDatabase`.
4. **FR-4 Threshold rewire:**
    - `Product::globalLowStockThreshold()` returns `ShopSettings::low_stock_threshold`. It resolves from the container on every call, with no static memoisation.
    - Remove the config key and update the docblock.
5. **FR-5 Behaviour preserved (US-5.1 AC2-4):**
    - A product override wins, including an override of 0.
    - Low means `0 < qty <= effective`; out means `qty = 0`.
    - A global threshold of 0 disables low warnings.
    - A changed and saved global value takes effect immediately, including on Product instances already loaded and in later `lowStock()` queries.
6. **FR-6 Tests:**
    - Rewrite the ProductTest cases that use `config(['app.low_stock_threshold' => …])` to use settings, keeping each test's intent.
    - Add a test for the seeded defaults.
    - Do not delete tests.

## Non-functional requirements

- **Performance:** the settings cache is off by default. That is acceptable, and changes must be visible immediately (US-5.1 AC4).
- **Security:** no routes or UI in this phase, and no secrets in the payload. Owner-only access is enforced later, in 2.4 and 2.8.
- **Quality gates:** Pint, PHPStan level 7 (including `database/settings`) and the affected Pest tests must pass.
- **Version control:** no commit, push or PR.

## User stories (Gherkin)

### Story 1: Global threshold lives in shop settings (US-5.1 AC1)

- Given a freshly migrated DB, When ShopSettings is resolved, Then `low_stock_threshold` is 5 and `Product::globalLowStockThreshold()` returns 5.
- Given the codebase, When grepping for `app.low_stock_threshold`, Then nothing matches outside `docs/`, and `config('app.low_stock_threshold')` is null.

### Story 2: Changing the global threshold applies immediately (US-5.1 AC2-4)

- Given products with qty 8 (no override) and qty 8 (override 2), When the global threshold is saved as 10, Then the first is low on the already-loaded instance and in `lowStock()`, and the second is not.
- Given a global threshold of 0, When products with qty 0 and qty 1 exist, Then `lowStock()` is empty and `outOfStock()` returns only the qty-0 product.

### Story 3: Sensible defaults (US-7.1)

- Given a freshly migrated DB, When ShopSettings is resolved, Then `currency=USD`, `timezone=config('app.timezone')` and `shop_name=config('app.name')`.
- Given the settings migration has already run, When `migrate` runs again, Then nothing happens and nothing fails.

### Story 4: Safe install

- Given the lock file, When the packages are installed, Then `filament/filament` stays at v4.13.4 and `migrate:fresh` creates the `settings` table.
- Given Feature tests with `RefreshDatabase`, When ShopSettings is resolved, Then no `MissingSettings` exception is thrown.

## Data model sketch

- **`settings`** (package table): `id`, `group`, `name`, `locked`, `payload` (json), timestamps, and a unique index on (`group`, `name`).
- **`ShopSettings`** (group `shop`):

    | Property              | Type            | Default                  | Validated in |
    | --------------------- | --------------- | ------------------------ | ------------ |
    | `shop_name`           | string          | `config('app.name')`     | 2.8          |
    | `currency`            | string ISO 4217 | `USD`                    | 2.8          |
    | `timezone`            | string IANA     | `config('app.timezone')` | 2.8          |
    | `low_stock_threshold` | int ≥ 0         | 5                        | 2.8          |

- `products.low_stock_threshold` stays the per-product override; `null` means "use the global setting".

## API contract sketch

None.

## Edge cases

- **Missing settings rows:** if the settings migration has not run, a `MissingSettings` exception is thrown. Deploys must run `migrate --force`.
- **Tests:** settings migrations must run under `RefreshDatabase`. Verify this.
- **Stale instances:** resolve ShopSettings from the container on every call, so the "without re-instantiation" test keeps working.
- **Timezone default:** the value is frozen when the migration runs. This is intended.
- **Negative global threshold:** nothing guards against it until Phase 2.8 validation. A negative value makes `lowStock()` return nothing.
- **Settings cache:** if it is enabled later, a deploy needs `settings:clear-cache`.

## Risks

- **R-1:** the plugin pins `filament/filament: self.version`. Running `-W` would upgrade Filament, which is not approved.
- **R-2:** check that `phpdocumentor/type-resolver` installs cleanly on PHP 8.5.
- **R-3:** `filament:upgrade` on autoload-dump may republish assets. Check `git status`.
- **R-4:** PHPStan level 7 covers `database/`, so the new migration must pass it too.

## Acceptance criteria

- AC1: `composer.json` requires both packages, and Filament stays at v4.13.4.
- AC2: After `migrate:fresh`, the `settings` table exists and ShopSettings returns `USD`, `UTC`, `5` and `config('app.name')`.
- AC3: `config('app.low_stock_threshold')` is null, and no reference to it remains outside `docs/`.
- AC4: `globalLowStockThreshold()` is 5 by default and follows saved settings immediately. Overrides are unaffected.
- AC5: With a global threshold of 0, `lowStock()` is empty and `outOfStock()` is still correct.
- AC6: `ProductTest.php` no longer uses the config key, and all its tests pass.
- AC7: Pint, PHPStan and the affected Pest files pass. Nothing is committed.

## Complexity

Small.
