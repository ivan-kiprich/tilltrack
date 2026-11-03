# Development Plan (backend): Phase 1.6 Sales

Runner: `XDEBUG_MODE=off /usr/bin/php8.5`. Generate with `make:model -mf --no-interaction`.

## Files to create

- Migrations (timestamps after 2026_10_20_220149, in FK order): create_sales_table, create_sale_items_table, create_sale_refunds_table, create_sale_refund_items_table. Complete per spec (decimal(10,2), unsignedInteger, status string(20) default completed + index + comment, uuid idempotency_key unique, explicit ->index() on every FK, sold_at/refunded_at indexed, FK actions per FR-1). `sales.number` string(20) nullable unique (C-1).
- Models (final, strict_types, #[Fillable], casts() incl. int FK casts, full @property docblocks): Sale, SaleItem, SaleRefund, SaleRefundItem.
- Factories: SaleFactory, SaleItemFactory, SaleRefundFactory, SaleRefundItemFactory.
- app/Support/Money.php (final, static toCents/fromCents).

## Files to modify

- AppServiceProvider::configureMorphMap: append sale => Sale, sale_refund => SaleRefund; update docblock.
- User: sales() (user_id), voidedSales() (voided_by). Product: saleItems().
- tests/Feature/Models/MorphMapTest.php: update exact-map toBe to 6 aliases (QA writes the other tests).

## Design

- Sale number (FR-3, OQ1): `created` model event (static booted) does `saveQuietly`-style update: `$sale->forceFill(['number' => 'S-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT)])->saveQuietly()`. Nullable+unique column. Model-owned so factories get it. Use `static::created` (runs inside caller transaction, so rollback removes the sale too; no orphan without number).
- Money: toCents parses with regex `^-?\d+(\.\d{1,2})?$` (OQ4: reject otherwise, InvalidArgumentException); integer math via string split, sign handled separately, no float/bcmath. fromCents: sign + intdiv(abs,100) + '.' + 2-digit padded remainder; -5 => '-0.05'.
- profit (NFR): accessor `Attribute::get`; uses `refunds` relation when loaded, otherwise loads it (`$this->refunds` lazy); callers eager-load `with('refunds')` (document; optionally `preventLazyLoading` already in place?-verify). Computes in cents via Money, returns fromCents. Formula applies to voided sales too (OQ3).
- countable scope: `#[Scope]` attribute style matching Product (scopes there use protected methods with Scope attribute) - `where('status','!=',Voided)`.
- SaleItem::refundableQuantity = max(0, quantity - refunded_quantity). product(): belongsTo withTrashed().
- Factories (OQ2): side-effect-free; default Sale has no items, totals 0.00 default random-free; withItems(n) (assert n>=1) uses afterCreating to create n SaleItems for the sale, then updates totals to exact cent sums (via Money) and saves. SaleItemFactory: product via Product::factory(), snapshot name/price/cost from product, quantity 1..5, line_total/line_cost computed in cents with Money; sale_id Sale::factory(). SaleRefundFactory: sale_id Sale::factory(), user, reason, amount/cost 0.00, refunded_at; does not touch parent counters/status. SaleRefundItemFactory: sale_item_id SaleItem::factory(); sale_refund resolved so refund->sale_id == item->sale_id (refund via SaleRefund::factory()->state(sale_id from item)); amount/cost derived from item unit snapshots * quantity (quantity <= item quantity). idempotency_key = fake()->uuid() (unique). voided(): status, voided_at, voided_by User::factory(), void_reason. soldAt(CarbonInterface).
- Fillable (OQ5): follow D-7, include all columns except id/number? number set by model event via forceFill; keep number out of fillable. Document that 5.1/6.x must set user_id/voided_by/totals/status server-side.
- No $hidden, no LogsActivity, no seeders.

## Open questions resolved

OQ1 nullable+unique, model-owned; OQ2 side-effect-free factories; OQ3 formula for voided; OQ4 reject; OQ5 follow D-7. All BA defaults adopted (no strong reason to deviate).

## Skills to invoke

laravel-best-practices, laravel-plugin:eloquent-patterns, laravel-plugin:laravel-conventions, php-foundation:php-conventions, php-foundation:php-testing (for MorphMapTest edit).

## Order

1 migrations -> 2 Money -> 3 models -> 4 User/Product relations + morph map + MorphMapTest -> 5 factories -> pint + phpstan -> run MorphMapTest and a quick factory smoke via existing tests (no tinker).

## Risks

- Number event failing mid-way (covered by transaction); SQLite unique on nullable number fine.
- Factory consistency (refund item/sale match; Date::use CarbonImmutable -> CarbonInterface type).
- Lazy loading of refunds in profit (N+1) - eager-load documented; check Model::preventLazyLoading in AppServiceProvider.
- Money edge cases: '-0.00', '.5', '1e3' rejected; large values fit int64.
- Starter-kit user deletion now blocked by FK restrict (Phase 2).
