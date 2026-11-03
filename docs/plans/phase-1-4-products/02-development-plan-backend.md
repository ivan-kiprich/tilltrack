# Development Plan (backend): Phase 1.4 Products

Inputs: `_brief.md` (binding Decisions 1-3 plus the carried-over BA recommendations) and `01-business-analysis.md`.
This is a planning pass only. No project source files have been changed.

## 1. Scope after decisions

| BA item                                                                                                     | Status in this phase                                           | Reason                       |
| ----------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------- | ---------------------------- |
| FR-1 `products` table                                                                                       | Implement: complete migration (columns, FK, indexes, `down()`) | User preference from 1.2/1.3 |
| FR-2 `Product` model, `category()`, casts, SoftDeletes; `Category::products()`                              | Implement                                                      | 1.3 D6 obligation            |
| FR-3 `effectiveLowStockThreshold()`, `isLowStock()`, `isOutOfStock()`, scopes `lowStock()` / `outOfStock()` | Implement                                                      | Decision 2                   |
| FR-4 global threshold read fresh on every evaluation                                                        | Implement as one config seam                                   | Decision 1                   |
| FR-5 `ProductFactory` + 4 states                                                                            | Implement                                                      |                              |
| FR-6 FK restrict, unique SKU, no DB name uniqueness                                                         | Implement (DB level)                                           |                              |
| `quantity` not fillable                                                                                     | Implement                                                      | Decision 3                   |
| Blank SKU normalised to null; name trimmed                                                                  | Implement (model mutators)                                     | Brief, BA G-4 / D-4          |
| `hasMany StockMovement` / `hasMany SaleItem`                                                                | **Deferred** to 1.5 / 1.6. No stubs                            | Brief                        |
| `App\Support\Money`                                                                                         | **Not in 1.4** (recommended for 1.6)                           | Brief                        |
| `LogsActivity` on Product                                                                                   | **Not in 1.4** (3.2)                                           | Brief                        |
| Seeders, policies, Filament, `ChangeStock`, `ShopSettings`                                                  | Not in scope                                                   | 1.8, 2.4, 3.x, 4.1, 1.7      |
| Tests                                                                                                       | Not written by backend; see section 7 for QA                   | User preference              |
| Docs (`docs/project-phases.md`)                                                                             | Not edited by backend                                          | User preference              |

**No HTTP surface.** No controllers, Form Requests, policies, routes or `Inertia::render` calls. There is **no Inertia props contract** in this phase; the frontend aspect has nothing to consume.

## 2. Environment facts (verified)

- Laravel 13.33, PHP 8.5, Pest 5.2, Larastan 3.12 at level 7 over `app/`, `bootstrap/app.php`, `config/`, `database/`, `routes/`.
- Tests run on SQLite `:memory:` with `RefreshDatabase` for `tests/Feature`; sqlite `foreign_key_constraints` is on by default, so FK `RESTRICT` fires in tests.
- `Illuminate\Config\Repository::integer(string $key, $default)` exists (line 112): returns `int`, throws if the value is not an int. Gives a PHPStan-clean typed read.
- `Factory::makeInstance()` wraps creation in `Model::unguarded()`, so factories can still set `quantity` although it is not fillable (Decision 3 is safe for factories).
- `.ai/rules` does not exist. `app/Support/` does not exist (not created in this phase).
- Model conventions (from `Category`/`User`): `declare(strict_types=1)`, `final`, `#[Fillable([...])]`, `casts()` method, class-level `@property` PHPDoc, `/** @use HasFactory<XFactory> */`, `#[Scope]` attribute on `protected` scope methods, `Attribute::make(set: ...)` mutators with `mb_trim`.
- `peck.json` (spelling check) was touched in 1.3 to whitelist words; `sku` may need to be added if peck flags it (see Risks).

## 3. Files

### Create

| File                                                              | Purpose                                                                                                   | How                                                                                                |
| ----------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| `app/Models/Product.php`                                          | Model: SoftDeletes, `category()`, casts, mutators, global-threshold seam, stock-status helpers and scopes | `php artisan make:model Product -mf --no-interaction`, then rewritten to conventions               |
| `database/migrations/2026_09_30_HHMMSS_create_products_table.php` | Full `products` schema                                                                                    | Generated by the command above (timestamp sorts after `2026_09_30_004943_create_categories_table`) |
| `database/factories/ProductFactory.php`                           | Realistic defaults + `lowStock()`, `outOfStock()`, `withThreshold(int)`, `withSku()`                      | Generated by the command above                                                                     |

### Modify

| File                      | Change                                                                                            | Why                                                                  |
| ------------------------- | ------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| `app/Models/Category.php` | Add `products(): HasMany<Product, $this>` and `@property-read Collection<int, Product> $products` | Deferred from 1.3 (D6)                                               |
| `config/app.php`          | Add one key `'low_stock_threshold' => 5` with a docblock comment                                  | Decision 1: config seam in an **existing** config file (no new file) |

Not touched: `.env`, `.env.example`, `phpstan.neon`, `DatabaseSeeder`, `AppServiceProvider`, routes, frontend, docs, tests.

## 4. Detailed design

### 4.1 Migration `create_products_table`

```php
Schema::create('products', function (Blueprint $table) {
    $table->id();
    $table->foreignId('category_id')
        ->index()
        ->constrained()
        ->restrictOnDelete();
    $table->string('name', 150)->index();
    $table->string('sku', 64)->nullable()->unique();
    $table->decimal('purchase_price', 10, 2);
    $table->decimal('selling_price', 10, 2);
    $table->unsignedInteger('quantity')->default(0)->index();
    $table->unsignedSmallInteger('low_stock_threshold')->nullable();
    $table->timestamps();
    $table->softDeletes();
});
```

`down()`: `Schema::dropIfExists('products');`

- `->index()` on `category_id` is explicit because SQLite does not index FK columns automatically (same as `categories.parent_id` in 1.3). On MySQL the FK reuses it.
- `constrained()` infers `categories`; `restrictOnDelete()` implements FR-6 / the deferred 1.3 test. ON UPDATE left default.
- No composite unique on `(category_id, name)`: validation-only (3.2 / 3.5).
- No index on `deleted_at`: volume is small (hundreds to low thousands); not needed.
- **SQLite-safe `down()`:** dropping the whole table removes its FK and indexes. `products` is the child of `categories`, so rollback order (products first, newer migration) stays valid.
- Anonymous class, `declare(strict_types=1)`, PHPDoc summaries on `up()`/`down()` as in the categories migration.

### 4.2 Config seam (`config/app.php`)

Add near the end of the array:

```php
/*
| Low Stock Threshold
| Shop-wide default used when a product has no own low_stock_threshold.
| Temporary seam: Phase 1.7 replaces the reader (Product::globalLowStockThreshold())
| with ShopSettings::low_stock_threshold.
*/
'low_stock_threshold' => 5,
```

- **No `env()` binding.** The value moves to the DB in 1.7; an env var would be throw-away and would require touching `.env.example`. Tests override with `config(['app.low_stock_threshold' => 10])`.
- Exactly **one reader** of this key (4.3). Nothing else in the codebase may call `config('app.low_stock_threshold')`.

### 4.3 Model `App\Models\Product`

Class shape:

- `declare(strict_types=1)`, `final class Product extends Model`
- `use HasFactory; use SoftDeletes;` with `/** @use HasFactory<ProductFactory> */`
- `#[Fillable(['category_id', 'name', 'sku', 'purchase_price', 'selling_price', 'low_stock_threshold'])]` — **no `quantity`** (Decision 3).
- `protected $attributes = ['quantity' => 0];` so a fresh, not-yet-refreshed instance mirrors the DB default and the stock helpers never see `null`.
- Class PHPDoc:
  `@property int $id`, `@property int $category_id`, `@property string $name`, `@property string|null $sku`, `@property string $purchase_price`, `@property string $selling_price`, `@property int $quantity`, `@property int|null $low_stock_threshold`, `@property Carbon|null $created_at`, `@property Carbon|null $updated_at`, `@property Carbon|null $deleted_at`, `@property-read Category $category`.
- No `$hidden` (brief: do not hide `purchase_price`; Filament edit forms rely on `attributesToArray()`).

`casts()`:

```php
return [
    'category_id' => 'integer',
    'purchase_price' => 'decimal:2',
    'selling_price' => 'decimal:2',
    'quantity' => 'integer',
    'low_stock_threshold' => 'integer',
];
```

(`deleted_at` datetime cast is added by `SoftDeletes`.)

Mutators:

- `name(): Attribute<string, string>` — `set: fn (string $value): string => mb_trim($value)` (same as `Category`).
- `sku(): Attribute<string|null, string|null>` — `set:` trim; if the trimmed value is `''` return `null`. Signature accepts `?string`. Case is preserved (no upper-casing; out of scope, noted for 3.2 / 9.2).

Relation:

```php
/** @return BelongsTo<Category, $this> */
public function category(): BelongsTo { return $this->belongsTo(Category::class); }
```

Global-threshold seam (the single place, Decision 1):

```php
/**
 * The shop-wide low-stock threshold, read fresh on every call.
 * Phase 1.7 rewires this method to ShopSettings::low_stock_threshold.
 */
public static function globalLowStockThreshold(): int
{
    return config()->integer('app.low_stock_threshold', 5);
}
```

- `public static` so later consumers (2.8 settings hint, 7.4 widget) can read it without an instance. Not memoised (no static property, no model attribute) -> FR-4.

Stock-status helpers (Decision 2):

```php
public function effectiveLowStockThreshold(): int
{
    return $this->low_stock_threshold ?? self::globalLowStockThreshold();
}

public function isOutOfStock(): bool
{
    return $this->quantity === 0;
}

public function isLowStock(): bool
{
    return $this->quantity > 0 && $this->quantity <= $this->effectiveLowStockThreshold();
}
```

- `??` only falls back on `null`, so an override of `0` is a real value (never low, only out).
- Low and out are mutually exclusive by construction (`> 0` vs `=== 0`).

Scopes (same semantics as the helpers):

```php
/** @param Builder<Product> $query */
#[Scope]
protected function lowStock(Builder $query): void
{
    $quantity = $query->qualifyColumn('quantity');
    $threshold = $query->qualifyColumn('low_stock_threshold');

    $query->where(function (Builder $query) use ($quantity, $threshold): void {
        $query->where($quantity, '>', 0)
            ->whereRaw("{$quantity} <= COALESCE({$threshold}, ?)", [self::globalLowStockThreshold()]);
    });
}

/** @param Builder<Product> $query */
#[Scope]
protected function outOfStock(Builder $query): void
{
    $query->where($query->qualifyColumn('quantity'), 0);
}
```

- The global value is **bound** (`?`), never interpolated; it is read when the scope is applied (query build time), which is "on every evaluation" for FR-4.
- Columns are qualified (`products.quantity`) so the scope is safe with joins (3.4 category filters, 7.4 widget).
- Wrapped in a nested `where` so it cannot leak OR conditions when combined with other constraints (Story 3).
- The interpolated parts are column names produced by `qualifyColumn()` from constants, not user input.
- SoftDeletes global scope still applies, so archived products are excluded by default.
- No "needs restock" scope in 1.4 (not requested). Consumers combine `lowStock()` OR `outOfStock()`; recommend 2.9/3.4/7.4 add a shared `needsRestock()` scope when first needed.

No `stockMovements()`, `saleItems()`, `LogsActivity`, or `Money` usage.

### 4.4 `Category::products()`

```php
/** @return HasMany<Product, $this> */
public function products(): HasMany { return $this->hasMany(Product::class); }
```

Plus `@property-read Collection<int, Product> $products` in the class PHPDoc. Placed after `children()`.

### 4.5 `ProductFactory`

`final class ProductFactory extends Factory`, `@extends Factory<Product>`, one-line PHPDoc per state.

`definition()`:

- `category_id` => `Category::factory()`
- `name` => `Str::title(fake()->unique()->words(3, true))` (unique to avoid collisions in large `count()`).
- Prices computed in integer cents to avoid float noise and to guarantee `selling >= purchase`:
  `$purchaseCents = fake()->numberBetween(100, 50_000); $sellingCents = $purchaseCents + fake()->numberBetween(0, $purchaseCents);`
  formatted via a private static helper `sprintf('%d.%02d', intdiv($cents, 100), $cents % 100)` -> 2-decimal strings.
- `quantity` => `fake()->numberBetween(20, 200)` (well above the default global 5).
- `low_stock_threshold` => `null`, `sku` => `null`.

States:

- `lowStock()` => `['quantity' => 1]`. Deterministic and order-independent: low for every effective threshold >= 1, so it also works in `withThreshold(3)->lowStock()` and `lowStock()->withThreshold(3)`, and when a test raises the global value. Limitation documented in the PHPDoc: with an effective threshold of `0` no quantity can be low.
- `outOfStock()` => `['quantity' => 0]`.
- `withThreshold(int $threshold)` => `['low_stock_threshold' => $threshold]`.
- `withSku()` => `['sku' => mb_strtoupper(fake()->unique()->bothify('SKU-####-????'))]` (13 chars, well under 64; 10^4 x 26^4 space).

## 5. Implementation order

1. `php artisan make:model Product -mf --no-interaction`.
2. Write the migration (4.1).
3. Add the config key (4.2).
4. Write `Product` (4.3), then add `Category::products()` (4.4).
5. Write `ProductFactory` (4.5).
6. `php artisan migrate:fresh` is **not** run by backend (database phase verifies); a `php -l` on each changed file is enough.
7. `vendor/bin/pint --dirty --format agent`, then `vendor/bin/phpstan analyse` (level 7).
8. Optional smoke: `php artisan test --compact tests/Feature/Models` to confirm no regression in existing Category/User tests (no new tests written).

## 6. Design decisions

| #   | Decision                                                                                                                                                                   | Rationale                                                                                                                        |
| --- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| D1  | Global-threshold seam = `Product::globalLowStockThreshold()` reading `config()->integer('app.low_stock_threshold', 5)`; key lives in existing `config/app.php`, no env var | Decision 1; single rewiring point for 1.7; no new config file; typed read passes PHPStan; test-overridable via `config([...])`   |
| D2  | Seam is a static method on `Product`, not a new `App\Support`/service class                                                                                                | No new base folder without approval; smallest surface; 1.7 changes one method body                                               |
| D3  | Scopes use a bound `COALESCE(products.low_stock_threshold, ?)`, qualified columns, nested `where`                                                                          | Matches phases doc; injection-safe; join-safe; no OR leakage                                                                     |
| D4  | `quantity` not fillable + `$attributes['quantity'] = 0`                                                                                                                    | Decision 3; helpers are correct on fresh instances; factories unaffected (unguarded)                                             |
| D5  | SKU mutator: trim, blank -> null; name mutator: trim                                                                                                                       | Prevents `""` collisions on the unique index (G-4); matches Category name precedent                                              |
| D6  | `lowStock()` state sets `quantity = 1` rather than forcing a threshold                                                                                                     | Deterministic, order-independent, does not silently add an override that would hide global-threshold behaviour in consumer tests |
| D7  | Prices generated in cents and formatted as strings                                                                                                                         | Guarantees 2 decimals and `selling >= purchase` without `Money` (deferred)                                                       |

## 7. Intended test cases (input for QA; backend writes none)

Suggested file: `tests/Feature/Models/ProductTest.php` (1.2/1.3 precedent); the FK-restrict cases may live there or in `CategoryTest.php`.

Schema

1. `products` columns equal the FR-1 set; `sku`, `low_stock_threshold`, `deleted_at` nullable, others not; `quantity` default 0.
2. Indexes: unique on `sku`; non-unique on `name`, `quantity`, `category_id`.
3. FK `category_id` -> `categories.id`, `on_delete = restrict`.

Integrity 4. Deleting a category with an active product throws `QueryException`; both rows remain. 5. Same with only an archived product. 6. Deleting an empty category still succeeds. 7. Duplicate non-null SKU throws `UniqueConstraintViolationException`, including against an archived product's SKU. 8. Two products with null SKU are allowed; two with `sku = '  '` / `''` are both stored as null (mutator). 9. Two products with the same name in the same category are allowed (no DB constraint); name is trimmed. 10. A product can belong to a level-3 category.

Model API 11. `$product->category` and `$category->products` resolve; archived products excluded from `products` by default, present via `withTrashed()`. 12. Prices read back as 2-decimal strings (e.g. `'12.50'`); `quantity` and `low_stock_threshold` are ints. 13. `quantity` is not mass-assignable: `Product::create([... 'quantity' => 50])` stores 0; `new Product()` has `quantity === 0`. 14. Soft delete sets `deleted_at`, hides from `Product::query()`; `restore()` brings it back.

Threshold / stock status 15. `effectiveLowStockThreshold()`: null override -> global (5); override 2 -> 2 regardless of global; override 0 -> 0. 16. Changing `config(['app.low_stock_threshold' => 10])` changes `effectiveLowStockThreshold()` on the **same instance** and changes `lowStock()` results without re-instantiation; overridden products unaffected. 17. Global 5, quantities {0,1,5,6}: `lowStock()` = {1,5}, `outOfStock()` = {0}. 18. qty 3 + override 2 -> in neither scope; qty 8 + override 10 -> in `lowStock()`. 19. Threshold 0 (override, and separately global): qty 0 -> out, not low; qty 1 -> neither. 20. For every fixture: `isLowStock()` equals `lowStock()` membership and `isOutOfStock()` equals `outOfStock()` membership (dataset-driven). 21. Archived product with qty 0 is not returned by either scope. 22. `lowStock()` combined with `whereIn('category_id', $category->selfAndDescendantIds())` returns the intersection; also with `orWhere` added afterwards on the outer query does not break the scope's grouping.

Factory 23. Default: has a category, null SKU, null threshold, not low, not out, `selling_price >= purchase_price`, prices match `/^\d+\.\d{2}$/`. 24. `lowStock()` -> `isLowStock()` true; `outOfStock()` -> quantity 0 and `isOutOfStock()` true; `withThreshold(3)` -> 3; `withThreshold(3)->lowStock()` valid and low. 25. `withSku()->count(20)` -> 20 distinct non-null SKUs, each <= 64 chars.

## 8. Risks and edge cases

- **Single-reader discipline:** if any later code reads `config('app.low_stock_threshold')` directly, 1.7 will miss it. Mitigation: seam PHPDoc says so; security/QA can grep for the key.
- **1.7 swap and caching:** `spatie/laravel-settings` loads values per settings instance; 1.7 must keep "fresh per evaluation" semantics (resolve from container each call or accept per-request caching explicitly).
- **Raw SQL in scope:** only qualified column names are interpolated; the threshold is bound. Safe, but flagged for security review.
- **Engine divergence** (SQLite vs MySQL): unsigned columns, case-insensitive SKU uniqueness, decimal rounding differ; validation phases 3.2/3.5 own the guards. Tests must not rely on the DB to reject negative quantity.
- **`lowStock()` factory state with threshold 0** cannot produce a low product (documented; by definition).
- **Config value type:** `config()->integer()` throws if someone sets a non-int (e.g. string from env in future). Intended fail-fast; tests must set an int.
- **Peck spelling check** may flag `sku` / `COALESCE` in identifiers or comments; if so add the word to `peck.json` `ignore.words` (1.3 precedent), not suppress the check.
- **Downstream obligations (for docs phase):** 1.5 adds `Product::stockMovements()`, 1.6 adds `Product::saleItems()`, `Money`, and the `SaleItem::product` `withTrashed` test; 1.7 rewires `Product::globalLowStockThreshold()` and removes the `app.low_stock_threshold` key; 3.2/3.5 add name-per-category and SKU validation.

## 9. Skills to invoke during implementation

`laravel:eloquent-patterns`, `laravel:laravel-conventions`, `php-foundation:php-conventions`, `php-foundation:composer-tooling` (pint/phpstan invocation only; no dependency changes), `php-foundation:php-testing` (only to shape the QA test list; no tests written).

## 10. Inertia props contract

None. This phase has no `Inertia::render` calls and no HTTP endpoints.
