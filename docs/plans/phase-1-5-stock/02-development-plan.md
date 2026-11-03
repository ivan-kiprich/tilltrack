# Development Plan (backend): Phase 1.5 Stock

Scope: DB-only feature. Backend writes complete migrations, models, factories and the provider change. artisan-specialist only verifies schema, runs migrations and may review indexes.

## Files to create (use `php artisan make:model StockReceipt -mf --no-interaction`, then `StockMovement`)

1. `database/migrations/2026_10_21_0001xx_create_stock_receipts_table.php` - id; `foreignId('user_id')->index()->constrained()->restrictOnDelete()`; `string('note',255)->nullable()`; `dateTime('received_at')->index()`; timestamps. Must sort before movements.
2. `database/migrations/2026_10_21_0002xx_create_stock_movements_table.php` - id; product_id FK restrictOnDelete (covered by composite index); user_id nullable FK nullOnDelete + index; `string('type',20)->comment('initial, stock_in, sale, void, refund, adjustment, import')`; `integer('quantity_change')`; `unsignedInteger('quantity_after')`; `string('reason',30)->nullable()->comment(...)`; note string(255) nullable; `nullableMorphs('reference')`; timestamps; `index(['product_id','created_at'])`. No DB enums.
3. `database/migrations/2026_10_21_0003xx_convert_user_morph_type_to_alias.php` (D-1) - idempotent data migration: `App\Models\User` -> `user` in `model_has_roles.model_type`, `model_has_permissions.model_type`, `activity_log.subject_type` and `causer_type` (guard with `Schema::hasTable`). down() reverses. Also convert `App\Models\Product` -> `product` and `Category` -> `category` in `activity_log.subject_type` for safety.
4. `app/Models/StockReceipt.php` - final, strict_types, `#[Fillable(['user_id','note','received_at'])]`, `@property` docblocks, `casts()` (user_id int, received_at datetime), `user(): BelongsTo<User,$this>`, `stockMovements(): MorphMany<StockMovement,$this>` via `morphMany(StockMovement::class,'reference')`, HasFactory generic.
5. `app/Models/StockMovement.php` - final; Fillable: product_id, user_id, type, quantity_change, quantity_after, reason, note, reference_type, reference_id (reference is set via `reference()->associate()` or factory; fillable for ledger columns per D-7); casts: type -> StockMovementType, reason -> StockAdjustmentReason, ints; `product(): BelongsTo` with `->withTrashed()` (D-3); `user(): BelongsTo` nullable; `reference(): MorphTo`. No immutability guard (D-4).
6. `database/factories/StockReceiptFactory.php` - user via `User::factory()`, note null/optional text, received_at `fake()->dateTimeBetween('-30 days','now')`.
7. `database/factories/StockMovementFactory.php` - default: StockIn-consistent (product, user, type stock_in, change positive 1..50, after = change + base, reference = StockReceipt factory). Use `afterMaking`/closure state so quantity_after >= 0 and reference attributes (reference_type/id) are set via `for(StockReceipt::factory(), 'reference')`. States: `initial()` (no reference, no reason, change>0), `stockIn(?StockReceipt)`, `adjustment(?StockAdjustmentReason)` (reason set, signed change, after>=0), `import()`, `negative()` (change<0, after>=0, type adjustment), `withoutUser()`. Sale/void/refund deferred to 1.6.
8. Tests (Pest, `php artisan make:test --pest`): `tests/Feature/Models/StockReceiptTest.php`, `StockMovementTest.php`, `MorphMapTest.php` per stories 1-5: schema columns/FKs (`Schema::hasColumns`, foreign keys via `Schema::getForeignKeys`; no comment assertions, D-6), relations, enum casts roundtrip, null reason, null reference, alias stored `stock_receipt`, `ClassMorphViolationException` for unmapped reference, `User::factory()->owner()->create()` stores `model_type='user'`, product force delete QueryException, archived product movement `product` loads, user delete: receipts -> QueryException, movements -> user_id null (SQLite FK pragma is on in Laravel), factory states valid.

## Files to modify

- `app/Providers/AppServiceProvider.php` - add `configureMorphMap()` called from `boot()`: `Relation::enforceMorphMap(['user'=>User::class,'product'=>Product::class,'category'=>Category::class,'stock_receipt'=>StockReceipt::class])`. (sale/sale_refund come in 1.6, which must append to this map; keep it in one place.)
- `app/Models/Product.php` - add `stockMovements(): HasMany<StockMovement,$this>` + `@property-read Collection<int, StockMovement>`.
- `app/Models/User.php` - add `stockMovements()` and `stockReceipts()` HasMany (D-2) + docblocks.

## Order

migrations (receipts, movements, data migration) -> models -> morph map -> relations on Product/User -> factories -> tests -> `vendor/bin/pint --dirty --format agent` -> `./vendor/bin/phpstan analyse` -> `php artisan test --compact` on new tests plus the existing suite subset (users/roles/products) to catch morph map regressions.

## Design decisions

1. Global enforced morph map must include user/product/category (spatie HasRoles + activitylog would otherwise throw); data migration converts legacy rows.
2. `StockMovement::product()` withTrashed so history of archived products is visible.
3. No DB enums; string columns with comments, enum casts in model.
4. Only explicit `user_id` indexes added; composite (product_id, created_at) serves the product FK.
5. No business invariants or immutability in models; deferred to ChangeStock (4.1)/policies (2.4).

## Skills to invoke during implementation

laravel-best-practices, laravel-plugin:eloquent-patterns, laravel-plugin:laravel-conventions, php-foundation:php-conventions, php-foundation:php-testing, testing-best-practices (project).

## Risks / edge cases

- Enforced morph map breaking existing tests/seeders that create roles (verify RoleSeeder, UserFactory::withRole, any Filament/Shield code referencing morph types); other packages with morph relations (notifications use `notifiable` morph -> User alias works via map; if `notifications` rows are written, they will store `user`; no existing rows expected; add to data migration if the table has data).
- Migration timestamps ordering (receipts before movements); name them explicitly.
- SQLite: unsigned not enforced, comments not stored; negative quantity_after not testable at DB level (E-3).
- Same-second ordering: tie-break by id is for 4.4.
- Factory consistency: default state creates a receipt per movement; quantity_after must be non-negative; negative state needs a base quantity larger than the change.
- Deleting a user with receipts fails (G-3), accepted.
- C-3: product force-delete in 3.3 must delete movements explicitly.

## Left for artisan-specialist

Run `php artisan migrate` and verify schema (indexes, FKs, comments on MySQL/Postgres if applicable); confirm the data migration is a no-op on a clean DB; no migration stubs remain.
