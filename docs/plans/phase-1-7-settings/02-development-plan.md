# Development Plan (backend): Phase 1.7 Settings Storage

Runner: `XDEBUG_MODE=off /usr/bin/php8.5` (`php` on PATH is /bin/php 8.5.12, same binary family; still use the explicit form). No commit/push/PR.

## Packages (pass 2)

- `composer require spatie/laravel-settings filament/spatie-laravel-settings-plugin:^4.0` WITHOUT -W. Verify `composer show filament/filament` is still v4.13.4 afterwards; if the resolver wants an upgrade, STOP and report (do not use -W).
- `php artisan vendor:publish --provider="Spatie\LaravelSettings\LaravelSettingsServiceProvider" --tag=migrations` (settings table migration; one concern, stub-level) and `--tag=settings` (config/settings.php, so `migrations_paths` = `database_path('settings')` is explicit and PHPStan/config is visible).
- After install check `git status` for assets republished by `filament:upgrade` (R-3) and PHP 8.5 compat of phpdocumentor/type-resolver (R-2).
- NOTE: the docs tooling (Boost search-docs / context7) was not exposed to this planning agent, so package facts below come from knowledge of spatie/laravel-settings v3 and MUST be verified in pass 2 with search-docs before relying on them: (a) default `migrations_paths` and that `php artisan migrate` also runs files in `database/settings`; (b) `make:settings-migration`; (c) fake API.

## Files to create

- `config/settings.php` (published; keep defaults, `settings` => [ShopSettings::class] only if auto-discovery is not enabled; prefer `auto_discover_settings` on `app/Settings`, otherwise register explicitly). Cache stays disabled.
- `database/migrations/{ts}_create_settings_table.php` (published package migration; artisan-specialist verifies unique(group,name)).
- `app/Settings/ShopSettings.php`: `final class ShopSettings extends Spatie\LaravelSettings\Settings`, strict_types, PHPDoc; public typed props `string $shop_name`, `string $currency`, `string $timezone`, `int $low_stock_threshold`; `public static function group(): string { return 'shop'; }`.
- `database/settings/{ts}_create_shop_settings.php` (generate with `php artisan make:settings-migration CreateShopSettings`): extends `SettingsMigration`, `up()` does `$this->migrator->add('shop.shop_name', config('app.name'))`, `shop.currency` => 'USD', `shop.timezone` => config('app.timezone'), `shop.low_stock_threshold` => 5. Cast config values to string (PHPStan level 7 over `database/`). `down()` optional `deleteIfExists` for each key.

## Files to modify

- `app/Models/Product.php`: `globalLowStockThreshold()` returns `app(ShopSettings::class)->low_stock_threshold` (resolve per call, no static cache); update docblock (remove "temporary seam" text, add `use App\Settings\ShopSettings`). Other methods/scope unchanged.
- `config/app.php`: remove the `low_stock_threshold` key and its comment block (L128-139). Leave `timezone` as is.
- `composer.json`/`composer.lock`: via composer only.
- `tests/Feature/Models/ProductTest.php` (I will do this myself in pass 2 to keep the suite green; QA then only adds the new tests): replace the 4 `config([...])` sites (L203, L216, L253, L265) with a small helper in the file, e.g. `setGlobalThreshold(int $value): void { $settings = app(ShopSettings::class); $settings->low_stock_threshold = $value; $settings->save(); }`. Intent per test is unchanged. Real save path is preferred over `ShopSettings::fake()`: it proves persistence + immediate effect on loaded instances, and RefreshDatabase rolls it back (verify the settings row reset between tests; if tests run without per-test migrate, rows persist via transaction rollback, which is fine).

## Tests QA should add (not me)

- `tests/Feature/Settings/ShopSettingsTest.php` (careful: `tests/Feature/Settings` already holds starter-kit profile/security tests; same directory is fine): seeded defaults (USD, config timezone, config app.name, 5); save persists and re-resolves; `config('app.low_stock_threshold')` is null; running `migrate` twice is a no-op; no MissingSettings under RefreshDatabase.
- Extend ProductTest for global threshold saved as 10 with a loaded instance (already covered by rewritten test) and global 0 (covered).

## Design decisions

1. Single source of truth: ShopSettings via container per call. Satisfies "without re-instantiation" because the Settings object is re-resolved/reloaded, never memoised in Product.
2. Settings migration (not a seeder) provides defaults so `migrate`, `migrate:fresh`, and RefreshDatabase all produce rows; defaults read config at migration time (frozen, intended per BA).
3. Currency stored as ISO code only; no validation in this phase (2.8).
4. Settings cache left off; no routes/policies/UI now (Owner-only gating in 2.4/2.8).
5. Test overrides via real `save()`, not fake, to keep DB-backed behaviour.

## Order

1 composer require + publish (check Filament version, git status) -> 2 ShopSettings -> 3 make:settings-migration + fill -> 4 Product rewire + config/app.php cleanup -> 5 ProductTest rewrite -> 6 `migrate:fresh` sanity (artisan-specialist verifies in the database phase) -> 7 pint --dirty, phpstan, `php artisan test --compact tests/Feature/Models/ProductTest.php` -> 8 `grep -rn "app.low_stock_threshold" . --exclude-dir=vendor --exclude-dir=docs --exclude-dir=node_modules` is empty.

## Skills to invoke

laravel-plugin:laravel-conventions, laravel-plugin:eloquent-patterns, php-foundation:php-conventions, php-foundation:composer-tooling, php-foundation:php-testing.

## Risks

- Composer resolver tries to bump Filament (plugin pins self.version): abort, no -W.
- Settings migrations not auto-run by `migrate` unless `migrations_paths` configured: confirm; ensure config published.
- PHPStan level 7: Settings props and `config()` mixed returns in the settings migration need casts; `database/settings` covered by `database/` path.
- Missing rows throw MissingSettings if migrations are skipped on deploy (document `migrate --force`).
- Negative global threshold unguarded until 2.8.
- `filament:upgrade` on autoload-dump may modify tracked files.
