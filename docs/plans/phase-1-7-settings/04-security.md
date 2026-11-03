# Security Review: Phase 1.7 – Settings Storage

## Summary

- Critical: 0
- High: 0
- Medium: 2 (documented as recommendations, both to be closed in Phase 2.8)
- Out of scope (Low/Info): 5

Scope reviewed (re-read from disk): `app/Settings/ShopSettings.php`, `app/Models/Product.php`, `config/app.php`, `config/settings.php`, `database/migrations/2022_12_14_083707_create_settings_table.php`, `database/settings/2026_10_27_185105_create_shop_settings.php`, `composer.json` / `composer.lock`, `tests/Feature/Models/ProductTest.php`, `tests/Feature/Settings/ShopSettingsTest.php`. The relevant vendor code was also inspected: `spatie/laravel-settings/src/SettingsCache.php`, the service provider, and the Filament plugin README.

This phase adds no routes, controllers, forms or UI. The only way to write settings today is through code, a migration or tinker. The attack surface is the storage and configuration layer plus the two new third-party packages.

## OWASP Top 10 walkthrough

| Category                      | Result                                                                                                                                                                                                                                                                                                                                                                                   |
| ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A01 Broken Access Control     | No new entry points. The Filament plugin's settings page is **open by default** (see Medium #2). No page exists yet.                                                                                                                                                                                                                                                                     |
| A02 Cryptographic Failures    | The payload holds no secrets: shop name, currency, timezone and threshold. Not using `encrypted()` properties is correct here. `app.cipher` is unchanged.                                                                                                                                                                                                                                |
| A03 Injection                 | Settings reads and writes go through the package's Eloquent repository with parameter binding. In `Product::lowStock()`, `$global` is an `int` that is passed as a bound value to `where()`, not concatenated. `qualifyColumn()` uses fixed column names. No raw SQL.                                                                                                                    |
| A04 Insecure Design           | Settings values have no domain-level invariants, for example a negative threshold (see Medium #1).                                                                                                                                                                                                                                                                                       |
| A05 Security Misconfiguration | `config/settings.php`: the cache is off by default and controlled by env, `encoder`/`decoder` are null (JSON), auto-discovery is limited to `app/Settings`, and the discovery cache is in `bootstrap/cache`. `app.debug` defaults to `false`. The `redis` repository entry is declared but unused, which is harmless.                                                                    |
| A06 Vulnerable Components     | No published advisories were found for `spatie/laravel-settings` 3.10.0 or `filament/spatie-laravel-settings-plugin` v4.13.4. Filament core v4.13.4 is past the fix for the latest v4 advisory (CVE-2026-48167, stored XSS in ImageColumn/ImageEntry, which affected releases up to 4.11.x). `composer audit` was **not run** because this agent has no shell tool. See Out of scope #1. |
| A07 Auth & Session            | Not touched.                                                                                                                                                                                                                                                                                                                                                                             |
| A08 Software & Data Integrity | `SettingsCache::get()` calls `unserialize()` without `allowed_classes`, but only when the settings cache is enabled. It is disabled. See Out of scope #2. The JSON payload is decoded with `json_decode`, so there is no object deserialization.                                                                                                                                         |
| A09 Logging & Monitoring      | There is no audit trail for settings changes. This was decided out of scope (OQ-4), and no write path exists yet. See Out of scope #3.                                                                                                                                                                                                                                                   |
| A10 SSRF                      | No outbound requests.                                                                                                                                                                                                                                                                                                                                                                    |

## Critical findings (FIXED)

None.

## High findings (FIXED)

None.

## Medium recommendations (NOT FIXED)

### 1. Settings values have no domain invariants — `app/Settings/ShopSettings.php:14-23`, `app/Models/Product.php:132-135`

**Issue:** `low_stock_threshold` accepts any `int`, including negative values. `currency` and `timezone` accept any string. `Product::globalLowStockThreshold()` returns the stored value unchecked.
**Impact once a write path exists (Phase 2.8):**

- A negative global threshold makes `lowStock()` return nothing, so low-stock warnings are silently suppressed. This is an integrity problem in the inventory alerts.
- An invalid `timezone` will throw `DateInvalidTimeZoneException` or `InvalidArgumentException` wherever it is applied for display (Phase 2.8). That can break every page that formats dates (self-inflicted DoS).
- An unknown `currency` code will break money formatting (Phase 2.5).
  **Recommended fix:**
- In the Phase 2.8 `ManageShop` form, validate `low_stock_threshold` as `integer|min:0`, `timezone` with Laravel's `timezone:all` rule, `currency` against an ISO 4217 allowlist, and `shop_name` as `required|string|max:…`.
- Optionally add defence in depth in the domain layer, for example clamp with `max(0, …)` in `globalLowStockThreshold()`, or validate in a `saving` hook on the settings class. Then non-form writers (tinker, seeders, future API) cannot persist bad values.
  **Why deferred:** There is no write path in this phase. Validation belongs to the Phase 2.8 settings page, as planned in the business analysis (edge case "Negative global threshold"). Adding a clamp now would change the documented semantics that QA has tested.

### 2. Filament settings pages are accessible to every panel user by default — `vendor/filament/spatie-laravel-settings-plugin` (installed in this phase)

**Issue:** Per the plugin README, `SettingsPage` places no access restriction on panel users. Also, `canEdit()` only controls saving: a user denied edit rights can still open the page and read all values.
**Impact:** If Phase 2.8 builds `ManageShop` without overriding `canAccess()`, any authenticated panel user, such as a Cashier, can change the shop name, currency, timezone and global threshold. This is broken access control (A01).
**Recommended fix:** In Phase 2.8, implement `public static function canAccess(): bool` on `ManageShop` so that only the Owner is allowed, using a Gate or Policy consistent with Phase 2.4. Add feature tests that assert a non-Owner gets a 403 both when viewing and when saving.
**Why deferred:** The page does not exist yet. This entry carries the requirement forward so it is not missed.

## Out of scope (Low/Info)

1. **`composer audit` not executed.** This agent has no shell tool. Web lookups found no advisories for the two new packages or the transitive packages they pulled in (`phpdocumentor/type-resolver` 2.0.0, `phpdocumentor/reflection-common` 2.2.0, `phpstan/phpdoc-parser` 2.3.5, `doctrine/deprecations` 1.1.6). Recommend running `composer audit` in post-checks (Phase 6).
2. **Settings cache uses `unserialize()` without `allowed_classes`** (`vendor/spatie/laravel-settings/src/SettingsCache.php:60`). It is only reachable if `SETTINGS_CACHE_ENABLED=true` and an attacker can write to the cache store. Laravel's own cache has the same trust model. If the cache is enabled later, use a dedicated, non-shared store with a prefix.
3. **No audit log for settings changes.** `spatie/laravel-activitylog` is already installed. When Phase 2.8 adds the write path, consider logging settings saves (causer plus old/new values). The payload holds no secrets, so it is safe to log.
4. **`shop_name` will be rendered as brand text (Phases 2.5 and 2.9).** It is safe as long as it goes through Blade `{{ }}` or React text nodes. Do not wrap it in `HtmlString` or `dangerouslySetInnerHTML`.
5. **Timezone default is frozen at migration time** (`database/settings/…_create_shop_settings.php:13`). This is intended behaviour and has no security impact.

## Fixes applied

None needed.

## Verification notes

- `Product::lowStock()` binding was checked: `$global` is strictly typed `int` from the settings class (`declare(strict_types=1)`) and is passed as a value, not a column, to `where()`.
- The settings migration (`database/settings/…`) uses only the package migrator with constant keys. The published table migration has the `unique(group, name)` constraint, which prevents duplicate or ambiguous rows.
- Tests (`ShopSettingsTest`, the `ProductTest` helper `setGlobalThreshold`) use the real `save()` path. None depends on insecure behaviour.
