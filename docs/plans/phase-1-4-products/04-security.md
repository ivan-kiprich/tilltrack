# Security Review: Phase 1.4 Products

Scope reviewed (re-read from disk):

- `app/Models/Product.php` (new)
- `app/Models/Category.php` (adds `products()` and PHPDoc)
- `config/app.php` (adds `low_stock_threshold`)
- `database/migrations/2026_09_30_101813_create_products_table.php` (new)
- `database/factories/ProductFactory.php` (new)
- `tests/Feature/Models/ProductTest.php` (new)
- `peck.json` (adds the dictionary word "sku")

This phase has no HTTP surface: no routes, controllers, Filament resources, Inertia props, API resources or form requests. Access control, CSRF and input validation are therefore forward-looking. They belong to the phases that add read and write paths: 2.4 (policies), 2.9 (shared props), 3.2-3.5 (Filament products and import), 4.1 (`ChangeStock`), 5.2/5.3 (Staff product list and search) and 9.2 (by-SKU lookup).

## Summary

- Critical: 0
- High: 0
- Medium: 1 (documented as a recommendation)
- Out of scope (Low/Info): 7 (1 Low, 6 Info)

No code changes were needed.

## Critical findings (FIXED)

None.

## High findings (FIXED)

None.

## Medium recommendations (NOT FIXED)

### 1. `purchase_price` is serialised by default, so every future Staff-facing read path must strip it explicitly. See `app/Models/Product.php:23`, `:32`, `:58` and `app/Models/Category.php:96-102`

**Issue:**
The phases doc (`docs/project-phases.md:109`) says `purchase_price` is "Never exposed to Staff". The model does not put it in `$hidden`. This is a deliberate, binding decision (brief, decision list), and it is correct for Filament: `EditRecord` fills the form from `attributesToArray()`, which respects `$hidden`, so hiding the attribute would blank the 3.2 edit form. The Filament panel is Owner-only (`User::canAccessPanel()` returns `isOwner() && is_active`, `project-phases.md:290`). The Filament docs also confirm that Filament exposes all non-`$hidden` model attributes to JavaScript in the Livewire snapshot. That is acceptable only because the panel is Owner-only.

The consequence is that confidentiality is **fail-open** everywhere else. `toArray()` and `toJson()` include `purchase_price`, and so does anything that calls them:

- `Inertia::render(..., ['products' => $query->paginate()])` or any Inertia prop holding a `Product` model or collection
- a `JsonResource` that returns `parent::toArray($request)` or `$this->resource->toArray()`
- `response()->json($product)`, and `@json($product)` in Blade
- a `Category` serialised with its `products` relation loaded. The new `Category::products()` makes `Category::with('products')` possible, and Categories are shown to Staff as filters in 5.2/5.3.
- the future `SaleItem` (1.6), when loaded with `product`, plus its own `unit_cost` column, which is a purchase-price snapshot (`project-phases.md:187`)

**Exploit / impact:**
There is no exploit today, because nothing serialises a Product to a client. The risk comes from Phases 2.9, 5.2, 5.3 and 9.2. A single controller that passes a model (or a relation-loaded Category) straight to Inertia would send every product's cost price to Staff in the page JSON (`data-page`), visible in the browser dev tools. That leaks margin data, a stated business secret, to a lower-privileged role. It needs no attacker skill.

**Recommended fix (in the phases that add the surfaces):**

1. **Staff surfaces (2.9, 5.2, 5.3, 9.2):**
    - Never pass Eloquent models or collections to `Inertia::render()` or `response()->json()`. Always go through an API Resource (for example the planned `ProductLookupResource`) whose `toArray()` lists fields explicitly: id, name, category, selling_price, quantity, stock_status. Never call `parent::toArray()`.
    - As defence in depth, select explicit columns in Staff queries, for example `->select(['id', 'category_id', 'name', 'sku', 'selling_price', 'quantity', 'low_stock_threshold'])`, so the value is never loaded. Keep `low_stock_threshold` in the list, because `isLowStock()` needs it.
    - Never eager-load `products` on Categories that are sent to Staff. Use `withCount('products')` instead.
2. **Tests:** keep the planned response-level assertions (`project-phases.md:353`, `:525`, `:540`, `:716`: "props never include `purchase_price`") and apply them to **every** Staff endpoint, including nested relations. Assert with `assertInertia(fn ($page) => $page->missing('products.data.0.purchase_price'))` or by walking the whole payload recursively. Extend them to `unit_cost`, `profit` and similar fields once 1.6 and 5.x land.
3. **Authorization (2.4):**
    - Model cost visibility as a Policy or Gate ability, for example `ProductPolicy::viewPurchasePrice(User $user)`. It must not be an inline `isOwner()` check in controllers or resources.
    - Resources that Owner and Staff share can then use `$this->when(Gate::allows('viewPurchasePrice', $this->resource), ...)`. Note that the 5.2 lookup page must omit the field even for the Owner (`project-phases.md:517`).
4. **Filament (3.2-3.4):** if any Filament page is ever opened to Staff, override `mutateFormDataBeforeFill()` on the Edit and View pages to `unset($data['purchase_price'])` for users who lack the ability. Hiding the form field is not enough, because the value would stay in the Livewire snapshot. Hide the table column with `->visible(fn (): bool => Gate::allows(...))` rather than only `->visibleFrom('md')`. Exports and global-search details must follow the same rule.
5. **Activity log (3.2, 8.1):** logging `purchase_price` with old and new values (`project-phases.md:378`) creates a second copy of the value in `activity_log.attribute_changes`. Keep the 8.1 viewer Owner-only, as planned, and never expose `Activity` records to Inertia.

**Why deferred:** there is no serialisation path in this phase. The binding user decision rules out `$hidden`, and the correct control is per surface (resources, policies and response tests), which belongs to the phases that create those surfaces. It is recorded here so that 2.4, 2.9, 5.2, 5.3 and 9.2 pick it up.

## Out of scope

**Low 1: the `quantity` guard is mass-assignment only (`Product.php:32`, `:45-47`).**
Leaving `quantity` out of `#[Fillable]` fails closed for `create()`, `fill()` and `update()`, which silently drop it. QA covers this ("quantity is not mass assignable and defaults to zero"). There is no global `Model::unguard()` anywhere in `app/`, `bootstrap/`, `config/`, `database/` or `routes/`.

The guard does not cover:

- `forceFill()` and `forceCreate()`
- direct assignment: `$product->quantity = ...; $product->save()`
- query-builder writes: `update()`, `increment()`, `decrement()`, `upsert()`
- Filament inline-editable table columns (`TextInputColumn` and similar), which set the attribute directly

Only the Owner or developer code can reach these paths, so this is an integrity risk, not a privilege escalation.

In 3.2-3.5 and 4.1:

- Never add an editable `quantity` column or field outside `ChangeStock`.
- Route the 3.5 import's stock through `ChangeStock`, not `upsert()`.
- Keep the "quantity is unchanged by an edit" test (`project-phases.md:384`).

**Info 1: injection (A03). Checked and clean.**
`lowStock()` (`Product.php:139-155`) and `outOfStock()` (`:162-166`) use only `where`, `whereColumn`, `whereNull` and `orWhere`:

- The column identifiers come from `qualifyColumn()` on hard-coded literals, and the grammar wraps them.
- The operators are hard-coded.
- The global threshold is an `int` from `config()->integer()`, bound as a PDO parameter.
- The nested closures keep the OR group isolated, which QA verified with `orWhere` composition and a join.

The development report's choice to avoid `whereRaw` with interpolated column names removed the only candidate raw-SQL path. There is no `DB::raw`, `whereRaw`, `selectRaw` or `DB::statement` in this change.

**Info 2: mass assignment of `category_id` (`Product.php:32`).**
`#[Fillable]` is an explicit allowlist: `id`, `quantity`, the timestamps and `deleted_at` are not fillable, and there is no `$guarded = []`. `category_id` must be fillable for the 3.2 form. Categories are one global catalogue with no tenant or ownership column (no `tenant`, `team_id` or `shop_id` anywhere in `app/` or `database/`), so assigning any category crosses no privilege boundary. The FK rejects non-existent ids. Validate `category_id` as `required|integer|exists:categories,id` in 3.2 and 3.5.

**Info 3: configuration seam (`config/app.php:128-139`, `Product.php:111-114`).**

- The value is a hard-coded `5` with no `env()` binding, so there is nothing to inject or leak and no secret involved.
- `config()->integer()` throws `InvalidArgumentException` on a non-int. If 1.7 or 2.8 ever back this with `env()` or settings storage, cast to `int` (or validate as `integer|min:0`, as 2.8 plans). Otherwise a mistyped value turns every stock-status render into a 500 (availability, not confidentiality).
- `APP_DEBUG` still defaults to `false` (`config/app.php:44`). No other config key changed.

**Info 4: exception and error disclosure.**
FK restrict (category delete), the unique `sku` index, and length or range overflows raise `QueryException` or `UniqueConstraintViolationException`, whose messages include SQL and bindings. The overflow cases are name > 150, sku > 64, threshold > 65535 and price > 99,999,999.99 on MySQL strict. The `string`-typed mutators (`Product.php:70-95`) raise `TypeError` on `null` or array input. All of these are only rendered when `APP_DEBUG=true`.

3.1, 3.2 and 3.5 must:

- validate first (`max:150`, `max:64`, `integer|min:0|max:65535`, `decimal:0,2|min:0|max:99999999.99`, and a unique SKU that includes archived rows)
- map the category-delete FK error to a notification, as already planned

**Info 5: output encoding of `name` and `sku`.**
Both are stored raw after `mb_trim`. React and Filament escape by default. Do not render them with `->html()`, `{!! !!}` or `dangerouslySetInnerHTML` in 3.x, 5.x or 9.2.

**Info 6: data integrity at the DB level (A08).**

- `purchase_price` and `selling_price` are signed decimals, so negative values are accepted.
- SQLite ignores `UNSIGNED` on `quantity` and `low_stock_threshold`.
- MySQL `_ci` collations make SKU uniqueness case-insensitive in production but not in tests.

Only the Owner writes these fields. The 3.2 and 3.5 validation (prices ≥ 0, case-insensitive SKU and name comparison) is the planned control, and QA already flagged the engine divergence.

**Checked and clean:**

- **Access control (A01):** there are no routes or authorization code in this diff, so nothing needs a Policy yet. `ProductPolicy` belongs to 2.4. Filament auto-discovers it, and 3.2 must not ship `ProductResource` before it exists.
- **Secrets and configuration (A02/A05):**
    - `.env`, `.env.backup` and `.env.production` are git-ignored (`.gitignore:18-20`).
    - `.env.example` is not changed.
    - No mail, queue, cache or credential config was touched.
- **Dependencies (A06):** `composer.json` and `package.json` are unchanged.
- **Logging (A09):** there is no `LogsActivity` on `Product`, by design (deferred to 3.2, per BA D-1 and FR-7). No sensitive data is logged by this change.
- **SSRF and deserialization (A10/A08):** not applicable.
- **Soft deletes:** archived products are excluded from default queries and from `Category::products()`, so Staff lookups built on the default scope will not surface archived items.
- **Factory and tests:** test-only code. The factory uses `fake()->unique()`, with no secrets or hardcoded credentials.
- **`peck.json`:** adds the dictionary word "sku", which has no security relevance.
