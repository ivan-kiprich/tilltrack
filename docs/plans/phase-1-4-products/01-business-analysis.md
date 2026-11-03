# Business Analysis: Phase 1.4 Products

## Executive summary

We are adding the `products` table, the `Product` model (soft delete = "archived"), its factory and states, and the `Category::products()` relation that was deferred from Phase 1.3. Almost every later phase uses Products: 3.2-3.5 (Filament product management and import), 4.x (stock), 5.x (sales, lookup), 7.4 (low-stock widget) and 9.2 (SKU lookup). The main job of this phase is to fix the stock-status semantics (ok / low / out) in one place, so the Filament list, the Inertia lookup, the dashboard widget and the badges all agree. This phase covers the database layer only: migration, model, factory and model tests. It has three dependency gaps: the global low-stock threshold (Phase 1.7 settings are not installed yet), the relations to StockMovement and SaleItem (their models come in 1.5 and 1.6), and `App\Support\Money` (not needed here).

Note: the `grill-me` interview step was not run because this subagent has no skill-invocation tool. The open questions below replace it and should go to the user.

## Sources

| ID  | Source                                                                                                                                                                                                                                        |
| --- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| S1  | `docs/plans/phase-1-4-products/_brief.md`                                                                                                                                                                                                     |
| S2  | `docs/project-phases.md` lines 100-124 (Phase 1.4)                                                                                                                                                                                            |
| S3  | `docs/project-phases.md` lines 11-24 (Architecture Decisions: Money, Settings, Stock integrity) and 41-51 (Phase 1 conventions)                                                                                                               |
| S4  | `docs/project-phases.md` lines 228-231 (1.7 ShopSettings, `low_stock_threshold` default 5) and 242-250 (Phase 1 Tests)                                                                                                                        |
| S5  | `docs/project-phases.md` consumers: 2.8/2.9 (threshold setting, `lowStockCount`), 3.1-3.5, 4.1-4.3, 5.1-5.4, 7.4, 9.2                                                                                                                         |
| S6  | `docs/user-stories.md` US-2.2 (lines 125-143), US-2.3, US-2.4 (162-174), US-2.7 (SKU/name matching), US-5.1 (385-396), US-5.2 (400-412), US-8.2                                                                                               |
| S7  | Precedent from 1.2 and 1.3: relations to models that don't exist yet are deferred (`phase-1-2-users-extension/02-development-plan-backend.md` Decision 1; `phase-1-3-categories/02-development-plan-backend.md` D6 names the 1.4 obligations) |
| S8  | `AGENTS.md` (no new dependencies without approval, `make:model -mf`, Pest, Pint, factories, conventions)                                                                                                                                      |
| S9  | Codebase scan (see "Codebase context")                                                                                                                                                                                                        |

## Functional requirements

| #    | Requirement                                                                                                                                                                                                                                                                                                                                                                                                                                                               | Source                            | Codebase status / notes                                                         |
| ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------- | ------------------------------------------------------------------------------- |
| FR-1 | The `products` table has these columns: `category_id` (FK to categories, restrict on delete, indexed); `name` string(150), indexed, not unique; `sku` string(64), nullable, unique; `purchase_price` and `selling_price` decimal(10,2), not null; `quantity` unsigned int, default 0, indexed; `low_stock_threshold` unsigned smallint, nullable; timestamps; `deleted_at`.                                                                                               | S2, S3                            | New. No migration exists.                                                       |
| FR-2 | Model `Product`: soft deletes (archived), `category()` BelongsTo, prices cast `decimal:2`, `quantity` and `low_stock_threshold` cast to int. `Category::products()` HasMany is added.                                                                                                                                                                                                                                                                                     | S2, S7 (1.3 D6)                   | `Category` exists (`app/Models/Category.php`) and has no `products()` yet.      |
| FR-3 | Stock status. `effectiveLowStockThreshold()` returns the product's override when it is set, and the global threshold otherwise. `isOutOfStock()` is true when `quantity = 0`. `isLowStock()` is true when `0 < quantity <= effective threshold`. The instance methods and the query scopes `lowStock()` / `outOfStock()` return **the same answers**. The scopes compare against `COALESCE(low_stock_threshold, <global>)` and bind the global value when the query runs. | S2, S4 tests, S6 US-5.1           | The global source is unresolved (OQ-1).                                         |
| FR-4 | A change to the global threshold takes effect on the next evaluation, for all products without an override. Nothing caches the global value on the model or in a static property.                                                                                                                                                                                                                                                                                         | S6 US-5.1 ("immediately affects") | Constrains the OQ-1 solution.                                                   |
| FR-5 | `ProductFactory` has realistic defaults: an existing or new category, prices with 2 decimals, selling price ≥ purchase price, a quantity comfortably above the default threshold, a null threshold and a null SKU. States: `lowStock()`, `outOfStock()`, `withThreshold(int)`, `withSku()` (unique SKU).                                                                                                                                                                  | S2                                | Pattern: `database/factories/CategoryFactory.php`, `UserFactory.php`.           |
| FR-6 | Integrity at DB level. A category that still has products (including archived ones) cannot be deleted (FK restrict). SKU is unique. Name uniqueness within a category is **not** enforced by the DB. It is validation-only, in 3.2 and 3.5.                                                                                                                                                                                                                               | S2, S4 tests, S6 US-2.2           | This is the deferred 1.3 test ("deleting a category that has products throws"). |
| FR-7 | Deferred, not implemented in 1.4: `hasMany StockMovement` (goes to 1.5), `hasMany SaleItem` (goes to 1.6), `App\Support\Money` (goes to 1.6, see D-2), and activity logging on Product (goes to 3.2).                                                                                                                                                                                                                                                                     | S7, S3                            | Precedent from 1.2 and 1.3.                                                     |

Out of scope: Filament `ProductResource` (3.2-3.4), import (3.5), `ChangeStock` (4.1), policies (2.4), `ShopSettings` (1.7), seeders (1.8), activity log (3.2).

## Resolved decisions (recommended; no stakeholder input needed)

- **D-1: Relations to StockMovement and SaleItem are deferred** to 1.5 and 1.6, following the precedent in 1.2 Decision 1 and 1.3 D6. There is no forward reference, no PHPStan stub or baseline, and no placeholder class. Phase 1.5 must add `Product::stockMovements()`, and 1.6 must add `Product::saleItems()`. The phases doc should say this under 1.5 and 1.6 so the obligation is not lost.
- **D-2: 1.4 needs no `App\Support\Money`.** Phase 1.4 does no arithmetic on prices, so only the `decimal:2` casts (which return strings) are needed. The factory can produce 2-decimal strings directly. **Gap:** `Money` has no owning sub-phase in 1.1-1.8. Its only mention is in the "Phase 1 Tests" list. Its first real consumer is 1.6 (`SaleFactory` "totals are consistent with the items", which needs cent arithmetic), followed by 5.1 `RecordSale`. Recommendation: assign `Money` and its unit test to **Phase 1.6**.
- **D-3: Threshold 0 means "no low-stock warning, only out-of-stock".** With the tested definition (`0 < qty <= threshold`), threshold 0 can never match `lowStock()`, so the product is only ever "ok" or "out". The same applies to a global threshold of 0 (allowed by 2.8, "int ≥ 0"). **Low and out are mutually exclusive.** Consumers that need "needs restock" (3.4 navigation badge, 7.4 widget, 2.9 `lowStockCount`) must combine the two explicitly, low OR out (see G-3).
- **D-4: Name uniqueness per category is validation-only** (S2 note). There is no DB composite unique, only the `name` index. 3.2 and 3.5 must enforce it: ignore archived products, compare case-insensitively (see E-5), and trim input. The Category precedent trims `name` on write, and Product should do the same for consistency.
- **D-5: Tests location.** Follow the 1.2 and 1.3 precedent of `tests/Feature/Models/ProductTest.php`, not the doc's `tests/Feature/Database/SchemaTest.php`. The "category with products cannot be deleted" test goes into `ProductTest` or `CategoryTest`.
- **D-6: Soft-delete test split.** The Phase 1 test "soft-deleted product is excluded from default queries but still loads through `SaleItem::product`" is split. The first half belongs to 1.4, and the `SaleItem::product` (`withTrashed`) half belongs to 1.6.

## Non-functional requirements

- **Performance:** Realistic volume is hundreds to low thousands of products (the DemoSeeder creates about 200). `COALESCE(low_stock_threshold, ?)` cannot use an index, and a full scan at this size is fine. `quantity` is indexed for the `outOfStock()` and quantity sorting cases. Add an explicit index on `category_id`: MySQL creates FK indexes automatically but SQLite does not, and 1.3 added `->index()` explicitly on `parent_id`. The global threshold lookup must be cheap enough to call once per row in list views (config or cached settings).
- **Security:** `purchase_price` must never reach Staff (S2, 2.9, 5.2, 5.4). **Do not** enforce this with the model's hidden attributes. Filament fills edit forms through `attributesToArray()`, which respects hidden attributes, so hiding the field would break the 3.2 edit form. The per-surface transformers (5.2 `ProductLookupResource`) and policies (2.4) are the control. Stock integrity (S3) is covered by OQ-3.
- **Portability (SQLite tests vs MySQL prod):** SQLite does not enforce `UNSIGNED`, so a negative `quantity` or threshold is accepted in tests but rejected in MySQL strict mode. SQLite enforces FK restrict (`foreign_key_constraints` is true by default in `config/database.php`), so the category-delete test is valid there.
- **Static analysis:** PHPStan level 7 on `app/` and `database/`. Use `@property` docblocks as in `Category`/`User`. Prices are `string` because `decimal:2` casts to string, `low_stock_threshold` is `int|null`, and `deleted_at` is `Carbon|null`. Relations need generic PHPDoc (`BelongsTo<Category, $this>`, `HasMany<Product, $this>`).
- **Conventions:** `declare(strict_types=1)`, `final` classes, `#[Fillable]` attribute, `casts()` method, the `#[Scope]` attribute for scopes (as in `Category::roots()`), PHPDoc summaries on factory states, `php artisan make:model Product -mf --no-interaction`, and `vendor/bin/pint --dirty --format agent`. There is no `.ai/rules` directory.

## User stories (Gherkin)

### Story 1: Products belong to a category and protect it from deletion

**As an** Owner
**I want** every product to belong to exactly one category, and a category that is in use to be undeletable
**So that** products are never orphaned (US-2.1, US-2.2)

**Acceptance criteria:**

- Given the migrations have run, When I inspect `products`, Then it has exactly the FR-1 columns with their nullability and defaults, a FK `category_id` → `categories.id` with on-delete restrict, a unique index on `sku`, and indexes on `name`, `quantity` and `category_id`.
- Given category C has a product, When C is deleted, Then a `QueryException` is thrown and both rows remain.
- Given category C has only an **archived** product, When C is deleted, Then it still throws (the archived row still references C).
- Given a product in C, Then `$product->category` is C and `$c->products` contains the product. Archived products are excluded by default.
- Given a nested category (level 2 or 3), When a product is attached to it, Then it saves (products can sit at any level, per the 1.3 decision).

### Story 2: Per-product threshold override vs global default

**As an** Owner
**I want** a product's own low-stock threshold to take precedence over the shop-wide default
**So that** alerts match how fast each product sells (US-5.1)

**Acceptance criteria:**

- Given the global threshold is 5 and a product with `low_stock_threshold = null`, When I ask for its effective threshold, Then it is 5.
- Given the same product with `low_stock_threshold = 2`, Then the effective threshold is 2, whatever the global value is.
- Given `low_stock_threshold = 0`, Then the effective threshold is 0, not the global value. Zero is a valid override, not "empty".
- Given the global threshold changes from 5 to 10, When the same product instance or query is evaluated again, Then products without an override use 10 and overridden products are unaffected.

### Story 3: Low-stock and out-of-stock queries and flags agree

**As an** Owner
**I want** "low stock" and "out of stock" to mean the same thing everywhere
**So that** the list badges, the widget and the navigation count never disagree (US-5.2)

**Acceptance criteria:**

- Given the global threshold is 5 and products with quantities 0, 1, 5, 6 (no override), When I query `lowStock()`, Then only the products with 1 and 5 are returned, and `outOfStock()` returns only the product with 0.
- Given a product with quantity 3 and override 2, Then it is in neither scope and `isLowStock()` is false.
- Given a product with quantity 8 and override 10, Then it is in `lowStock()` although the global is 5.
- Given threshold 0 (override or global) and quantity 0, Then it is out of stock and not low. With quantity 1, it is neither.
- For every product in the fixtures, `isLowStock()` equals membership in `lowStock()`, and `isOutOfStock()` equals membership in `outOfStock()`.
- Given an archived product with quantity 0, Then neither scope returns it by default.
- Given `lowStock()` is combined with a category filter (`whereIn category_id ...`), Then the result is the intersection. The scope does not leak OR conditions.

### Story 4: Archiving is a soft delete

**As an** Owner
**I want** removing a product to archive it rather than erase it
**So that** sales history stays correct (US-2.4)

**Acceptance criteria:**

- Given a product, When it is deleted through the model, Then `deleted_at` is set, it is missing from `Product::query()`, and it is present in `Product::withTrashed()`.
- Given an archived product, When it is restored, Then it appears in default queries again.
- Given an archived product with SKU "ABC", When a new product with SKU "ABC" is created, Then the unique constraint rejects it. Archived products keep their SKU (see E-3).
- (1.6) Given a sale item of an archived product, Then `SaleItem::product` still loads it.

### Story 5: Factory states produce the scenarios later phases need

**As a** developer writing tests for 3.x, 5.x and 7.x
**I want** product factory states that reliably produce ok, low, out-of-stock and SKU'd products
**So that** tests are short and deterministic

**Acceptance criteria:**

- Given `Product::factory()->create()` with the default global threshold, Then the product is neither low nor out of stock, has a category, a null SKU, a null threshold, and `selling_price >= purchase_price`.
- Given `->lowStock()`, Then `isLowStock()` is true. Given `->outOfStock()`, Then `quantity = 0` and `isOutOfStock()` is true.
- Given `->withThreshold(3)`, Then `low_stock_threshold = 3`.
- Given `->withSku()->count(20)`, Then 20 distinct non-null SKUs of at most 64 characters are created.
- Every state and combination (e.g. `withThreshold(3)->lowStock()`) creates a valid record.

## Data model sketch

- **products** (new)
    - `id` PK
    - `category_id` FK → categories.id, **restrict** on delete, indexed
    - `name` string(150), not null, indexed (not unique)
    - `sku` string(64), nullable, **unique**. NULLs are distinct on both engines, so there can be many products without a SKU.
    - `purchase_price`, `selling_price` decimal(10,2), not null. Maximum 99,999,999.99.
    - `quantity` unsigned int, default 0, indexed
    - `low_stock_threshold` unsigned smallint, nullable (0-65535; null means use the global value)
    - `created_at`, `updated_at`, `deleted_at`
- **Relationships**
    - Product * → 1 Category (`category`); Category 1 → * Product (`products`, new in 1.4)
    - Product 1 → * StockMovement (goes to 1.5, FK restrict on the movements side)
    - Product 1 → * SaleItem (goes to 1.6, FK restrict; `SaleItem::product` uses `withTrashed`)
- **Derived (not stored):** effective threshold and stock status (ok / low / out).
- **Invariants:** quantity ≥ 0 (DB in MySQL; `ChangeStock` in 4.1 everywhere); quantity changes only through `ChangeStock` (OQ-3); name unique per category among non-archived products (validation, 3.2 and 3.5).

## API contract sketch

There are no HTTP endpoints in this phase. The contracts below are for later consumers.

- **Model API:** `Product::category()`, `Category::products()`, `effectiveLowStockThreshold(): int`, `isLowStock(): bool`, `isOutOfStock(): bool`, the `lowStock()` / `outOfStock()` scopes, and the SoftDeletes API (`withTrashed`, `onlyTrashed`, `restore`).
- **Global threshold seam (OQ-1):** exactly one place that answers "what is the global threshold right now". 1.7 and 2.8 rewire this place to `ShopSettings::low_stock_threshold` without changing any call site.
- **Consumers:** 2.9 `lowStockCount` (low + out); 3.4 badges, filters and navigation badge; 5.2 and 5.3 `stock_status` `ok|low|out`; 7.4 widget (low + out, ordered by quantity ascending); 3.5 import (SKU then name match); 9.2 by-SKU lookup.

## Codebase context (for the dev phase)

| Area              | Location                                                                               | Notes                                                                                                                                                                                                                        |
| ----------------- | -------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Model pattern     | `app/Models/Category.php`                                                              | `final`, `#[Fillable]`, `casts()`, class `@property` docblock, `#[Scope]` attribute scopes, `name` trim mutator via `Attribute::make(set: mb_trim)`                                                                          |
| Model to extend   | `app/Models/Category.php`                                                              | Add `products(): HasMany<Product, $this>` and its `@property-read` docblock. `selfAndDescendantIds()` returns `list<int>` (the phases doc says `Collection<int>`; minor doc drift), which is used by later category filters. |
| Factory pattern   | `database/factories/CategoryFactory.php`, `UserFactory.php`                            | `final`, `@extends Factory<Model>`, one-line PHPDoc per state. `CategoryFactory` uses `fake()->unique()`.                                                                                                                    |
| Migration pattern | `database/migrations/2026_09_30_004943_create_categories_table.php`                    | Anonymous class, `foreignId()->index()->constrained()->restrictOnDelete()`, reversible `down()`                                                                                                                              |
| Test pattern      | `tests/Feature/Models/CategoryTest.php`                                                | Pest `test()`; schema assertions via `Schema::getColumns/getIndexes/getForeignKeys`; `->throws(QueryException::class)` for FK tests                                                                                          |
| Enums             | `app/Enums/StockMovementType.php` etc.                                                 | Not used by 1.4                                                                                                                                                                                                              |
| Missing pieces    | none of `app/Support/`, `config/` shop/inventory keys, `spatie/laravel-settings` exist | OQ-1, D-2. There is no `.ai/rules` directory.                                                                                                                                                                                |
| Engines           | `phpunit.xml` SQLite `:memory:`; MySQL in prod                                         | See NFR portability                                                                                                                                                                                                          |

## Conflicts and gaps

- **C-1 (dependency): global threshold vs Phase 1.7.** S2 requires scopes bound to "the global setting", but `ShopSettings` only arrives in 1.7, and pulling it forward adds a composer dependency. The dependency is approved in the Architecture Decisions table, but the orchestrator's constraint is "no new dependencies without approval". See OQ-1.
- **C-2: doc says `hasMany StockMovement and SaleItem` in 1.4; precedent says defer them.** Resolved by D-1.
- **G-1: `Money` has no owning sub-phase** (D-2). Recommend 1.6.
- **G-2: "Quantity is changed only via `ChangeStock`" is a convention with no enforcement point before 4.1.** See OQ-3.
- **G-3: no "needs restock" (low OR out) definition.** 3.4 (navigation badge), 7.4 (widget) and 2.9 (`lowStockCount`) all need low + out. It is not required in 1.4, but each consumer must combine the two scopes the same way. US-5.2's navigation "count badge of low-stock products" is wording that conflicts with 3.4 "low + out-of-stock". Clarify in 3.4.
- **G-4: blank SKU.** Forms and imports often send `""` rather than null. Two products with `sku = ""` violate the unique index. Blank SKUs should be normalised to null (and trimmed) on write, in the model or by every writer.
- **G-5: archived products keep their SKU and still count against category deletion.** 3.1 needs a message such as "category has archived products", and 3.2, 3.5 and 9.2 need a rule on whether archived SKUs can be reused or matched. They cannot be reused at DB level.

## Edge cases & error scenarios

- E-1: Threshold 0 (override or global): never low, only out (D-3). An override of 0 must not fall back to the global value, because 0 is not null.
- E-2: The global threshold changes between two reads in the same request or test. The value must not be memoised on the model or in a static property (FR-4).
- E-3: Unique SKU across archived rows. Creating a new product with an archived product's SKU fails. Restoring is fine.
- E-4: Blank or whitespace SKU (G-4). SKU case: MySQL `_ci` collation treats "abc123" and "ABC123" as duplicates, but SQLite does not, so tests and prod disagree. 3.2 and 9.2 validation should compare case-insensitively.
- E-5: Product name case and whitespace: the same MySQL/SQLite divergence applies to the per-category uniqueness validation (3.2, 3.5 must use case-insensitive comparison).
- E-6: Negative quantity or threshold: SQLite accepts it silently and MySQL rejects it. Tests must not rely on the DB for this guard (4.1 `InsufficientStockException`).
- E-7: A threshold above 65535 overflows the smallint. 3.2 and 3.5 validation must cap it.
- E-8: A price above 99,999,999.99 or with more than 2 decimals: MySQL rounds or rejects, SQLite stores it as-is. Validation (3.2, 3.5) must enforce `decimal:0,2` and a max.
- E-9: A category deleted while products reference it, including archived ones → `QueryException`. 3.1 pre-checks with `withTrashed`.
- E-10: A product moved to another category (3.2 edit): name uniqueness is re-checked against the target category.
- E-11: Concurrent quantity changes: out of scope here, handled by `ChangeStock` with `lockForUpdate` (4.1). 1.4 must not add any other quantity write path.
- E-12: Factory SKU and name collisions over large `count()` calls. Use unique generators. `lowStock()` must stay low even if a test changes the global threshold, which suggests an explicit threshold in that state. This is a dev decision.

## Verifiable acceptance criteria

1. FR-1: `Schema::getColumnListing('products')` equals the FR-1 column set. Nullability is as specified (`sku`, `low_stock_threshold` and `deleted_at` nullable; the others not). `quantity` defaults to 0. `migrate:rollback` drops the table.
2. FR-1/FR-6: a FK `category_id` → `categories.id` with `on_delete = restrict`, a unique index on `sku`, and non-unique indexes on `name`, `quantity` and `category_id`.
3. FR-6: deleting a category with an active or archived product throws `QueryException`, and the rows remain. Deleting an empty category still succeeds.
4. FR-6: a duplicate non-null SKU throws `UniqueConstraintViolationException`. Two products with null SKUs are allowed, and so are two products with the same name in the same category (no DB constraint).
5. FR-2: `category` and `Category::products` relations resolve. Archived products are excluded from `products` by default. Prices read back as 2-decimal strings.
6. FR-3: `effectiveLowStockThreshold()` returns the override (including 0) when set, and the global value otherwise.
7. FR-3: with global 5 and quantities {0,1,5,6}, `lowStock()` returns {1,5} and `outOfStock()` returns {0}. Overrides move products in or out as in Story 3. Archived products are excluded.
8. FR-3: `isLowStock()` / `isOutOfStock()` agree with scope membership for every fixture, including threshold 0.
9. FR-4: changing the global value in a test changes the `lowStock()` results and `effectiveLowStockThreshold()` for non-overridden products without re-instantiating anything.
10. FR-5: every factory state and combination creates a valid record with the documented properties (Story 5).
11. FR-7/D-1: no `stockMovements()` / `saleItems()` relations, no `App\Support\Money`, and no `LogsActivity` in 1.4.
12. Non-regression: the existing suite stays green, and Pint and PHPStan level 7 pass.

## Risks & dependencies

- **1.7 rewiring risk:** if the global threshold is read in more than one place, 1.7 will miss one and the badges will disagree. Mitigation: a single seam (OQ-1).
- **Engine divergence** (unsigned, case-insensitive uniqueness, decimals) between SQLite tests and MySQL prod. Validation phases (3.2, 3.5) must cover it.
- **Downstream obligations created here:** 1.5 adds `stockMovements()`; 1.6 adds `saleItems()`, `Money`, and the `SaleItem::product` `withTrashed` test; 3.1 adds the archived-products delete message; 3.2 adds name uniqueness validation, the blank-SKU rule and the activity log; 3.4, 7.4 and 2.9 need a consistent low + out definition.
- **Dependency on 1.3** (merged): `categories` table and `CategoryFactory`.

## Open questions for stakeholders

1. **Where does the global low-stock threshold come from in 1.4 (before `ShopSettings` exists)?**
    - (a) **Recommended:** a single placeholder seam backed by an app config value (default 5, matching the 1.7 default), read fresh on every evaluation. Tests can override it. Phase 1.7 swaps that one seam to `ShopSettings::low_stock_threshold` without changing the scopes, methods or tests beyond how they set the value. This adds no dependency and keeps phases separate.
    - (b) Pull Phase 1.7 forward (install `spatie/laravel-settings` + plugin, and create the `settings` table and `ShopSettings`). This matches the doc's final design immediately, but it grows 1.4's scope and needs explicit go-ahead for the composer change.
    - (c) Callers pass the global value as a parameter (`effectiveLowStockThreshold(?int)` and scope arguments). This pushes the lookup into 5+ consumers and makes it easy for them to disagree, so it is not recommended.
2. **Confirm the stock-status semantics:** low and out are mutually exclusive; low is `0 < qty <= effective threshold`; threshold 0 disables low warnings (the product is only ever ok or out); an override of 0 does not fall back to the global value. And for "count of low-stock products" in navigation (US-5.2 vs 3.4): does it count low only, or low + out? Recommend **low + out** (per 3.4).
3. **Should `quantity` be protected from mass assignment in 1.4** (not fillable), so "changed only via `ChangeStock`" is enforced at the model level before 4.1 exists? Recommend **yes**. 3.2 creates the product with quantity 0 and then calls `ChangeStock` for the initial stock (as the doc already describes). Factories are unaffected because they bypass fillable. The trade-off is that 3.5 import and 3.2 must never mass-assign quantity.

## Estimated complexity

**small**: one migration, one model with a relation, two scopes and three helpers, one factory with four states, a one-method addition to `Category`, and one feature test file. The only design decision with lasting impact is the global-threshold seam (OQ-1).
