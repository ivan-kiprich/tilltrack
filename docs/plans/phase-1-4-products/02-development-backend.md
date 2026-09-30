# Backend implementation: Phase 1.4 Products

Created: `app/Models/Product.php`, `database/migrations/2026_09_30_101813_create_products_table.php` (complete schema), `database/factories/ProductFactory.php`.
Modified: `app/Models/Category.php` (`products()` + PHPDoc), `config/app.php` (`low_stock_threshold` => 5).

Decisions: single config seam `Product::globalLowStockThreshold()` (config()->integer); quantity not fillable with `$attributes['quantity']=0`; name/sku trim mutators (blank sku -> null); scopes use qualified columns and nested wheres.

Deviation: `lowStock()` scope avoids raw SQL. It is `quantity > 0 AND (quantity <= low_stock_threshold OR (low_stock_threshold IS NULL AND quantity <= ?bound global))`, which is semantically identical to COALESCE and passes PHPStan level 7 (whereRaw with interpolated column names was rejected as non-literal-string).

Lint: pint clean, phpstan 0 errors. Existing tests/Feature/Models: 36 pass. Migration not run. No Inertia contract (no HTTP surface).
