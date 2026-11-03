# Security Review: Phase 1.5 Stock (stock_receipts, stock_movements, enforced morph map)

Scope reviewed (re-read from disk): `app/Providers/AppServiceProvider.php`, `app/Models/StockMovement.php`, `app/Models/StockReceipt.php`, `app/Models/Product.php`, `app/Models/User.php`, `database/migrations/2026_10_20_220147_create_stock_receipts_table.php`, `database/migrations/2026_10_20_220148_create_stock_movements_table.php`, `database/migrations/2026_10_20_220149_convert_model_morph_types_to_aliases.php`, `database/factories/StockMovementFactory.php`, `database/factories/StockReceiptFactory.php`, `tests/Feature/Models/MorphMapTest.php`. I also checked the framework's MorphTo resolution code (`vendor/laravel/framework/src/Illuminate/Database/Eloquent/Relations/MorphTo.php:201-210`, `Concerns/HasRelationships.php:497-500`).

This phase adds no routes, controllers, Filament resources or other HTTP entry points. Nothing in it can be reached by a user yet.

## Summary

- Critical: 0
- High: 0
- Medium: 2 (written up as recommendations, not fixed)
- Out of scope (Low/Info): 5

## Critical findings (FIXED)

None.

## High findings (FIXED)

None.

## Medium recommendations (NOT FIXED)

### 1. The morph map is only enforced on write. `reference_type` is mass-assignable and not validated, so a stored class name gets instantiated when `reference` is read — app/Models/StockMovement.php:42, :89-92

**Issue:** `Relation::enforceMorphMap()` (AppServiceProvider.php:44) only takes effect in `Model::getMorphClass()`, which runs when Eloquent writes a morph type through `associate()` or a morphMany create. When the relation is read, `MorphTo::createModelByType()` calls `Model::getActualClassNameForMorph($type)`. That returns the raw stored string when it isn't a map key, and then runs `new $class` (MorphTo.php:203-205). `reference_type` is in `#[Fillable]`, so code like `StockMovement::create($request->validated())` or `fill($input)` can save any string to it, including a fully qualified class name.
**Exploit:** No exploit path exists today, because nothing writes movements from user input. The path opens once a later writer (ChangeStock in 4.1, Filament in 4.2-4.4, or the 1.8 import) passes request data through without an allowlist. An attacker would set `reference_type` to any autoloadable class with a zero-argument constructor. The next time anyone reads `$movement->reference` (history views, eager loads), that class is instantiated. That is a gadget-style primitive: constructor and destructor side effects, plus a 500 error or DoS on every page that loads the row. The same applies to rows written by raw `DB::table()` inserts. The claim in 01-business-analysis.md that "the morph map keeps FQCNs out of the DB" is only true for writes that go through Eloquent relations.
**Recommended fix:** Do one of these:
(a) Remove `reference_type` and `reference_id` from `#[Fillable]` and set the reference only through `$movement->reference()->associate($model)`, which is checked against the map. Factories are unaffected because they run unguarded.
(b) Keep them fillable but add a `reference_type` mutator that throws unless the value is null or `array_key_exists($value, Relation::morphMap())`.
Either way, add a test that `reference_type = 'App\\Models\\User'` is rejected. In ChangeStock (4.1), never accept the reference type from request input. Derive it from the domain object.
**Why deferred:** This is Medium because nothing reachable exploits it now. Fillable ledger columns were also an explicit design decision (D-7 in 01-business-analysis.md), and changing that contract belongs to the 4.1 ChangeStock design, not this schema-only phase.

### 2. Ledger and attribution columns are mass-assignable (`user_id`, `type`, `quantity_change`, `quantity_after`) — app/Models/StockMovement.php:34-44, app/Models/StockReceipt.php:24

**Issue:** `user_id` (the actor) is fillable on both `StockMovement` and `StockReceipt`, along with the computed balance `quantity_after`. The ledger is meant to be append-only and to serve as an audit trail (D-4), but the model enforces nothing. Any future writer that fills from request input lets the caller (a) attribute a movement or receipt to another user and (b) record a `quantity_after` that doesn't match `products.quantity`.
**Recommended fix:** In ChangeStock (4.1), always set `user_id` from `auth()->id()` (or the explicit actor argument) and compute `quantity_after` on the server inside the same locked transaction. Never take these from input. Consider removing `user_id` and `quantity_after` from `#[Fillable]` and setting them explicitly with `forceFill()` in the action. Policies (2.4) should deny update and delete on `StockMovement` outright.
**Why deferred:** No writer exists in this phase, and D-4 and D-7 deliberately push immutability and the writer contract to 2.4 and 4.1.

## Out of scope (Low/Info)

- **Rolling back the data migration fails closed (Info).** `convert_model_morph_types_to_aliases::down()` restores FQCNs while the provider still enforces the alias map. `HasRoles` would then look for `model_type = 'user'`, find no match, and users would effectively lose their roles. That denies access rather than granting it, so it isn't a security risk, but it is an availability trap to keep in mind when rolling back. The migration itself is safe: table names, column names and values are hardcoded constants, it uses the query builder with bound parameters, it has no raw SQL, and it is idempotent.
- **Unconverted legacy FQCNs (Info).** The data migration only maps User, Product and Category. A row in `activity_log` or `model_has_*` that names any other class (for example a Spatie `Role`) is left as is. It still resolves on read through the FQCN fallback described in Medium 1. Writing new morph rows for an unmapped model (for example `activity()->performedOn($role)`) will throw `ClassMorphViolationException`, which fails closed. Later phases must add their aliases (sale, sale_refund), as the provider docblock already says.
- **Attribution lost on user hard delete (Low).** `stock_movements.user_id` uses `nullOnDelete`, so hard-deleting a user erases who made their movements. This is the documented design (users are deactivated, not deleted). Receipts use restrict on delete. If the audit trail matters for compliance, make sure the account-deletion flow from the starter kit is disabled for staff and owners (see G-3 in the BA doc).
- **No DB-level constraints on `type` or `reason` (Info).** Enum casts reject unknown values when a row is read (ValueError), but the database will store any string up to 20 or 30 characters. A CHECK constraint or the single-writer rule in 4.1 would cover this.
- **No activity logging on StockReceipt or StockMovement (Info).** The movement table is itself the audit ledger, so this is acceptable. Revisit when edit or void flows are added in 1.6 and later.

Checked and clean:

- Mass assignment: every touched model uses explicit `#[Fillable]`, and nothing uses `$guarded = []`. `Product.quantity` remains non-fillable.
- `User` still hides `password`, `two_factor_*` and `remember_token`.
- No raw queries (`DB::raw`, `whereRaw`, `DB::statement`) in the changes.
- `.env`, `.env.backup` and `.env.production` are gitignored, and there are no hardcoded credentials.
- No dependency changes, so A06 doesn't apply.
- No outbound requests (A10), no deserialization of untrusted data (A08), and no logging of sensitive data (A09).
- Foreign keys: `product_id` restrict and `stock_receipts.user_id` restrict preserve ledger integrity.
- Tests do not rely on insecure behavior.
