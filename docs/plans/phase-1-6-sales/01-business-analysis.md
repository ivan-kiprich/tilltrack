# Business Analysis: Phase 1.6 – Sales (schema, models, factories, Money)

> Written by the orchestrator from the business-analyst report (the agent has no Write tool).

## Executive summary

This phase adds the persistent sales domain: sales, their lines, and refunds with refund lines. Prices and costs are snapshotted on each line so that revenue and profit stay correct after later price edits. It also adds the integer-cents `Money` helper required by the Money architecture decision, and wires sales and refunds into the stock-movement ledger through the morph map. It is schema and model work only, and it is the foundation for RecordSale (5.1), Store Sale (5.4), Sales History, Details, Void and Refund (6.1-6.4) and SalesReport (7.1).

## Sources

- S1 `docs/plans/phase-1-6-sales/_brief.md`
- S2 `docs/project-phases.md` (L23 Money decision; L41-51 conventions; L161 morph map; L163-231 Phase 1.6; L248-256 Phase 1 tests; L505-640 downstream consumers 5.1, 5.4, 6.1-6.4, 7.1)
- S3 `docs/user-stories.md` (US-4.2, US-4.3, US-4.4, US-4.5, US-6.1, US-6.3, US-6.4)
- S4 Phase 1.5 artifacts: `docs/plans/phase-1-5-stock/01-business-analysis.md` (D-1..D-7, G-3), `04-security.md` (Medium 1 and 2), commit 742697f
- S5 Codebase as of branch `phase-1-6-sales`

## Codebase findings (validation)

| Item                                                                                  | State                                                                     | Location                                                           |
| ------------------------------------------------------------------------------------- | ------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| `SaleStatus` enum (Completed, PartiallyRefunded, Refunded, Voided; HasLabel/HasColor) | Exists, reuse it                                                          | `app/Enums/SaleStatus.php`                                         |
| `StockMovementType::Sale/Void/Refund`                                                 | Exists                                                                    | `app/Enums/StockMovementType.php`                                  |
| `stock_movements.reference` (nullableMorphs) + `StockMovement::reference()` morphTo   | Exists                                                                    | migration `2026_10_20_220148_*`, `app/Models/StockMovement.php:89` |
| Enforced morph map (user, product, category, stock_receipt)                           | Exists, append sale/sale_refund                                           | `app/Providers/AppServiceProvider.php:42-50`                       |
| `MorphMapTest` asserts the exact map with `toBe([...])`                               | Will fail and must be updated                                             | `tests/Feature/Models/MorphMapTest.php:15-23`                      |
| `User::sales()`                                                                       | **Absent** (deferred from 1.2), add it                                    | `app/Models/User.php`                                              |
| `Product::saleItems()`                                                                | Absent, add it                                                            | `app/Models/Product.php`                                           |
| `App\Support` folder / `Money`                                                        | Absent, new folder (spec-sanctioned, S2 L23)                              | —                                                                  |
| Sales tables/models/factories                                                         | Absent, no duplication                                                    | —                                                                  |
| Date factory is `CarbonImmutable`                                                     | `Date::use(CarbonImmutable::class)`                                       | `AppServiceProvider.php:57`                                        |
| App timezone `UTC`; SQLite FK enforcement on (`DB_FOREIGN_KEYS` default true)         |                                                                           | `config/app.php:70`, `config/database.php:42`                      |
| Test layout precedent: `tests/Feature/Models/*Test.php`, `tests/Unit/Enums/*`         | No `tests/Feature/Database/SchemaTest.php` exists                         | `tests/`                                                           |
| Starter-kit account deletion (`$user->delete()`)                                      | Will hit FK restrict for users with sales or refunds (same as G-3 in 1.5) | `app/Http/Controllers/Settings/ProfileController.php:57`           |
| `.ai/rules`                                                                           | Not present                                                               | —                                                                  |

Patterns to follow (from 742697f): `declare(strict_types=1)`, `final class`, `#[Fillable([...])]` attribute (not `$fillable`), a `casts()` method that includes integer casts for FK ids, full `@property` / `@property-read` docblocks, generic relation return types (`BelongsTo<User, $this>`), and `withTrashed()` on product relations used for history. Migrations use `foreignId()->index()->constrained()->restrictOnDelete()`, `->comment()` on status columns, and are created with `make:model -mf`. Tests are Pest, assert schema through `Schema::getColumns/getIndexes/getForeignKeys`, and do not assert DB comments (D-6, because SQLite has no comments). Use `/usr/bin/php8.5` with `XDEBUG_MODE=off`.

## Functional requirements

1. **FR-1 Schema (S2 L164-221).** Create `sales`, `sale_items`, `sale_refunds` and `sale_refund_items` exactly as specified. Money columns are `decimal(10,2)`, quantities are `unsignedInteger`, and `status` is `string(20)` with default `completed`, an index and the comment `completed, partially_refunded, refunded, voided`. Uniques: `sales.number` and `sales.idempotency_key` (uuid). Indexes: `sales.sold_at`, `sales.status`, `sale_refunds.refunded_at`, plus an explicit index on every FK (1.4/1.5 precedent D-5). FK actions:
    - `sales.user_id`: restrict
    - `sales.voided_by`: nullOnDelete
    - `sale_items.sale_id`: cascade
    - `sale_items.product_id`: restrict
    - `sale_refunds.sale_id`: restrict
    - `sale_refunds.user_id`: restrict
    - `sale_refund_items.sale_refund_id`: cascade
    - `sale_refund_items.sale_item_id`: restrict

    Defaults: `refunded_quantity` 0 and `returned_to_stock` true.

2. **FR-2 Sale model (S2 L224, S1 L9-10).**
    - Relations: `recordedBy()` → User via `user_id`, `voidedBy()` → User via `voided_by`, `items()` HasMany SaleItem, `refunds()` HasMany SaleRefund, `stockMovements()` MorphMany as `reference`.
    - Casts: `status` → SaleStatus, money columns → `decimal:2`, `sold_at`/`voided_at` → datetime.
    - `profit` accessor: total_amount − total_cost − Σ(refunds.amount − refunds.cost_amount), computed in integer cents via Money and returned as a 2-decimal string.
    - `countable()` scope: excludes `voided`.
3. **FR-3 Sale number (S2 L169, S1 L14).** After insert, `number` = `S-` + id left-padded with zeros to 6 digits (ids ≥ 1,000,000 simply grow longer and still fit in 20 characters). It applies to every creation path, including factories.
4. **FR-4 Line and refund models (S2 L225-226, S1 L10).**
    - SaleItem: `sale()`, `product()->withTrashed()`, `refundItems()` HasMany. `refundableQuantity(): int` = max(0, quantity − refunded_quantity).
    - SaleRefund: `sale()`, `user()`, `items()` HasMany SaleRefundItem, `stockMovements()` MorphMany as `reference`.
    - SaleRefundItem: `saleRefund()`, `saleItem()`.
    - `decimal:2` casts on money and a boolean cast on `returned_to_stock`.
5. **FR-5 Cross-model wiring (S1 L11-12, S2 L75/L118/L227).**
    - Morph map gains `sale` => Sale and `sale_refund` => SaleRefund. The existing 4 aliases stay unchanged.
    - New relations: `Product::saleItems()`, `User::sales()`, and an inverse for voids (e.g. `User::voidedSales()`). Whether the inverse exists is the developer's call; the brief says "if useful".
6. **FR-6 Money (S2 L23, L256).** `App\Support\Money::toCents(string): int` and `fromCents(int): string` use pure integer and string arithmetic, with no floats and no bcmath. `fromCents` always returns exactly 2 decimals and a leading `-` for negatives. Other helpers are optional, and only those needed by this phase should be added.
7. **FR-7 Factories (S2 L229-231).**
    - `SaleFactory`: `voided()` sets status, voided_at, voided_by and void_reason. `soldAt(CarbonInterface)` sets sold_at. `withItems(int)` creates n items and sets totals to their exact sums. Every sale gets a unique uuid `idempotency_key`.
    - `SaleItemFactory`: snapshots are coherent (`line_total = quantity × unit_price`, `line_cost = quantity × unit_cost`, `product_name` = the product's name).
    - `SaleRefundFactory` and `SaleRefundItemFactory`: amounts are derived from the referenced sale item's snapshots, and the refund item belongs to the same sale as its refund.

## Non-functional requirements

- **Performance:**
    - `profit` is read per row in 6.1 lists and summaries. It must work with eager-loaded refunds or an aggregate, without one query per row. The design is up to the developer.
    - Indexes support the 7.1 queries: `sold_at` for non-voided sales and `refunded_at` for refunds.
- **Accuracy:**
    - All PHP money arithmetic uses integer cents (S2 L23), and SQL aggregates stay on DECIMAL.
    - decimal(10,2) allows a maximum of 99,999,999.99 (9,999,999,999 cents), which fits in a 64-bit int.
- **Security:**
    - Cost and profit fields exist on the models. Hiding them from Staff is a presentation concern for 5.4 (explicit props) and 6.x (Owner-only Filament). Do not use model `$hidden`, because the Owner needs them.
    - Carry-over from 1.5 Medium 1: Sale and SaleRefund become morph _targets_. Tests and examples should link movements with `reference()->associate()` rather than mass-assigning `reference_type`.
    - Carry-over from 1.5 Medium 2: `user_id`, `voided_by`, totals and `status` are attribution and financial fields. If they stay fillable (D-7 precedent), the 5.1/6.3/6.4 writers must set them on the server and never from request input.
- **Compliance/Audit:**
    - Sales are never deleted: voids keep the record (US-4.4).
    - FK restrict on users means users with sales or refunds can't be hard-deleted. That is intended, because users are deactivated rather than deleted (US-1.3).
    - Activity logging for void/refund is done manually in 6.3/6.4, so there is no `LogsActivity` trait in 1.6.
- **Portability:** must work identically on MySQL (prod) and SQLite in-memory (tests). Unsigned and DB comments are not enforced on SQLite.

## User stories (Gherkin)

### Story 1: Persist a sale with snapshotted lines (US-4.2)

**As a** developer building RecordSale (5.1)
**I want** a sale and its lines to store number, recorder, time, prices, costs and totals
**So that** history and profit stay correct after products change

- Given a product priced 12.50 with cost 8.00, When a sale with one item of qty 2 is created via `Sale::factory()->withItems(...)`, Then line_total = '25.00', line_cost = '16.00', and the sale totals equal the sums of its lines.
- Given a sale is created, When it is reloaded, Then `number` equals `S-` + zero-padded id (e.g. id 123 → `S-000123`) and `status` is `SaleStatus::Completed`.
- Given a sale line exists, When its product's selling_price is later changed, Then the line's `unit_price` and `product_name` stay unchanged.
- Given two sales with the same `idempotency_key`, When the second is inserted, Then a unique constraint violation is raised.

### Story 2: History survives product archiving (US-6.4, S2 L253)

**As an** Owner
**I want** old sale lines to keep showing their product
**So that** archived products don't break sale details

- Given a sale item whose product is soft-deleted, When `$item->product` is loaded, Then the product is returned and `Product::query()` excludes it.
- Given a product with sale items, When it is force-deleted, Then the DB rejects it (restrict).

### Story 3: Profit and countable sales (US-6.1, US-6.3, US-4.4)

**As an** Owner
**I want** per-sale profit, and voided sales excluded from totals
**So that** reports reflect real earnings

- Given a sale with total 100.00 and cost 60.00 and no refunds, Then `profit` is '40.00'.
- Given the same sale with refunds (25.00 / 15.00) and (10.00 / 6.00), Then `profit` is '26.00'.
- Given a sale sold below cost, Then `profit` is a negative 2-decimal string (e.g. '-5.00').
- Given one completed, one partially refunded, one refunded and one voided sale, When `Sale::countable()` is queried, Then exactly the first three are returned.

### Story 4: Refund bookkeeping (US-4.5)

**As a** developer building RefundSale (6.4)
**I want** refund headers and lines, and refundable quantities per line
**So that** over-refunding can be prevented

- Given a sale item with quantity 5 and refunded_quantity 2, Then `refundableQuantity()` is 3; with refunded_quantity 5 it is 0.
- Given a refund with two refund items, Then `$refund->items`, `$refundItem->saleItem`, `$refund->sale` and `$sale->refunds` resolve correctly.
- Given a sale refund with items, When the refund is deleted, Then its refund items are deleted (cascade). Given a sale item referenced by a refund item, When it is deleted, Then the DB rejects it (restrict).
- Given a sale that has refunds, When deleting the sale is attempted, Then the DB rejects it (restrict).

### Story 5: Stock ledger links to sales and refunds (US-4.3, US-4.4, US-4.5)

**As an** Owner
**I want** each sale, void and refund movement to point at its sale or refund
**So that** stock history explains every change

- Given a stock movement whose reference is associated to a Sale, Then `reference_type` is stored as `sale` and `$sale->stockMovements` contains it.
- Given a movement associated to a SaleRefund, Then `reference_type` is `sale_refund` and `$refund->stockMovements` contains it.
- Given the morph map, Then it equals exactly {user, product, category, stock_receipt, sale, sale_refund}.

## Acceptance criteria (verifiable)

- AC1 Column listing, nullability, indexes (`sales.number`/`idempotency_key` unique; `status`, `sold_at`, `refunded_at` and every FK indexed) and FK on_delete values match the spec, checked with Schema::getColumns/getIndexes/getForeignKeys as in StockMovementTest.
- AC2 Every created Sale has `number === 'S-'.str_pad(id, 6, '0', STR_PAD_LEFT)`, including factory-made sales.
- AC3 `Sale::factory()->withItems(3)`: total_amount = Σ line_total and total_cost = Σ line_cost, to the cent, and each line_total = quantity × unit_price.
- AC4 profit = total − cost − Σ(refund amount − cost_amount). Tested with 0, 1 and 2 refunds, and a negative result is possible.
- AC5 `Sale::countable()` returns completed, partially_refunded and refunded sales, and excludes voided ones.
- AC6 `refundableQuantity()` = quantity − refunded_quantity, never below 0.
- AC7 A soft-deleted product still resolves via `SaleItem::product`.
- AC8 StockMovement `reference()->associate($sale|$refund)` stores `sale`/`sale_refund`, and `$sale->stockMovements` returns it.
- AC9 `Money::toCents('12.50') === 1250` and `fromCents(1250) === '12.50'`, plus negatives, '0.05' and invalid input.
- AC10 Deleting a user with sales throws (restrict); deleting the voiding user nulls `voided_by`.
- AC11 A duplicate `idempotency_key` throws a QueryException.

## Data model sketch

- **Sale**
    - Fields: id, number (unique), user_id → User (restrict), status (SaleStatus), total_amount, total_cost, sold_at, idempotency_key (uuid, unique), voided_at?, voided_by? → User (nullOnDelete), void_reason?, timestamps.
    - Relationships: has many SaleItem (cascade) and SaleRefund (restrict); morph-many StockMovement as `reference`.
- **SaleItem**
    - Fields: id, sale_id → Sale (cascade), product_id → Product (restrict, read withTrashed), product_name, quantity, unit_price, unit_cost, line_total, line_cost, refunded_quantity (default 0), timestamps.
    - Relationships: has many SaleRefundItem.
- **SaleRefund**
    - Fields: id, sale_id → Sale (restrict), user_id → User (restrict), reason, amount, cost_amount, refunded_at (indexed), timestamps.
    - Relationships: has many SaleRefundItem (cascade); morph-many StockMovement as `reference`.
- **SaleRefundItem**
    - Fields: id, sale_refund_id → SaleRefund (cascade), sale_item_id → SaleItem (restrict), quantity, amount, cost_amount, returned_to_stock (default true), timestamps.
- **User** (extended): sales(), optional voidedSales(). **Product** (extended): saleItems().
- Invariants enforced by actions and factories, not by the DB:
    - Σ lines = sale totals.
    - Σ refund items = refund amount and cost.
    - refunded_quantity = Σ refund item qty.
    - A refund item's sale_item belongs to the refund's sale.
    - The status matches the refunded quantities.

## API contract sketch

This phase has no HTTP endpoints. The internal PHP contract consumed downstream is:

- `Money::toCents(string $amount): int`, `Money::fromCents(int $cents): string`
- `Sale::profit` (accessor, 2-decimal string), `Sale::countable()` scope, `Sale->number`
- `SaleItem::refundableQuantity(): int`
- Relations: `Sale::recordedBy/voidedBy/items/refunds/stockMovements`, `SaleItem::sale/product/refundItems`, `SaleRefund::sale/user/items/stockMovements`, `SaleRefundItem::saleRefund/saleItem`, `User::sales`, `Product::saleItems`
- Factories: `Sale::factory()->withItems(int)->soldAt(CarbonInterface)->voided()`
- Downstream endpoints that will rely on this: `POST /sales` (5.4: `lines[]`, `idempotency_key`), `GET /sales/{sale}/done` (5.4).

## Edge cases & error scenarios

- Number generation:
    - Insert succeeds, then the number update fails (e.g. a transaction rollback in 5.1): no sale may be left without a number.
    - Two concurrent inserts: the number is derived from the id, so there are no collisions.
- Idempotency key: the second insert fails on the unique constraint. 5.1 must catch this and return the existing sale. On MySQL the key is char(36).
- Money input:
    - '12.5', '12', '0.05', '-3.40' and '1000000.00' are valid.
    - '12.345', '1,234.56', '' and 'abc' are not. Proposed default: throw InvalidArgumentException rather than silently round.
    - Values between -1 and 0 must keep their sign: fromCents(-5) → '-0.05'.
- `decimal:2` casts return strings, so comparisons in tests must use strings ('12.50').
- profit:
    - It can be negative.
    - It needs refunds. If they are not eager-loaded, it causes N+1 queries in lists.
    - For a voided sale it follows the formula (see OQ3).
- refundableQuantity: if bad data makes refunded_quantity greater than quantity, the result is clamped to 0.
- A refund item can reference a sale item from a different sale. The DB does not block this, so 6.4 must validate it, and factories must not produce it.
- A partially refunded sale cannot be voided (6.3). That rule lives in the action, not the schema.
- Deleting a sale with no refunds cascades to its items, but stock movements that reference it (morph, no FK) would be orphaned. Sales must never be deleted, and policies (2.4) should deny it.
- A user with sales or refunds can't be deleted through the starter-kit Profile destroy, which raises a QueryException. Same as G-3 in 1.5; handled in Phase 2.
- `soldAt()` must accept CarbonImmutable because of the app-wide `Date::use(CarbonImmutable)`. Type-hint `CarbonInterface`.
- Timezone: `sold_at` is stored in UTC (app.timezone). Shop-timezone day boundaries are handled in 6.1/7.1.
- `withItems(0)` would produce a sale with no lines, which is invalid under US-4.2. Proposed default: require n ≥ 1.

## Conflicts & gaps

- **C-1 (S2 L169 internal).** `number` is a non-null unique string but is "generated from id after insert". Proposed default: nullable + unique, assigned during creation in the model lifecycle.
- **C-2 (S1 L14 vs S2 L510).** The brief puts number generation in this phase. 5.1 says "RecordSale … generates number". Proposed default: the model owns it, so factories produce valid numbers, and 5.1 relies on it.
- **C-3 (S2 L161 vs code).** The spec's morph map lists only sale, sale_refund and stock_receipt. The code already has user, product and category (1.5 D-1). Keep all six.
- **C-4 (S2 L249 vs precedent).** The Phase 1 tests list names `tests/Feature/Database/SchemaTest.php`, but phases 1.2-1.5 used `tests/Feature/Models/*`. Follow the precedent, and put Money in `tests/Unit/Support/MoneyTest.php`.
- **C-5 (S2 L224 wording).** "profit = total − cost − refunds" is ambiguous. The brief (S1 L9) clarifies it as Σ(refund.amount − refund.cost_amount), which is consistent with US-4.5 and 7.1. Per-sale profit is lifetime. Report-level date attribution of refunds is a 7.1 concern.
- **C-6 (Architecture L20).** "Audit of sale changes" uses activitylog, but 6.3 logs manually. There is no LogsActivity trait on sales in 1.6.
- **G-1.** Spec does not say whether refund factories update the parent's `refunded_quantity` or status (see OQ2).
- **G-2.** Spec does not say whether a default `Sale::factory()` should include items (see OQ2).
- **G-3.** The Money input contract (accepted formats, rounding or rejection) is not specified. A default is proposed above.

## Risks & dependencies

- Depends on 1.5 (stock_movements, morph map) and the 1.1 SaleStatus enum. Both are present.
- Risk: the denormalised `refunded_quantity` and the totals can drift from their children. Only 5.1 and 6.4 may write them, inside transactions.
- Risk: `MorphMapTest` breaks until updated. It is a deliberate tripwire.
- Risk: when Phase 9.1 adds a discount, it will add `subtotal_amount` and pro-rated refunds. Keep `total_amount` meaning "amount charged" so the profit formula stays valid.
- Risk: the 1.5 morph and fillable security recommendations still apply. New fillable financial and attribution columns widen the attack surface for future writers.

## Open questions (proposed defaults)

1. Should `sales.number` be nullable+unique so it can be assigned after insert (proposed), or should it use a placeholder value? And is model-level generation (proposed) acceptable instead of RecordSale-owned generation?
2. Should factories stay side-effect-free, with no default items and no refund factory updating parent counters or status (proposed)? Or should they always produce fully consistent aggregate states?
3. Should `Sale::profit` return the formula for voided sales (proposed), or '0.00'?
4. Money: reject values with more than 2 decimals or with thousand separators (proposed), or round half-up?
5. Should sale fillable lists exclude attribution and financial columns, setting them server-side through forceFill? Proposed: follow D-7 (fillable) now and revisit in 5.1, as with 1.5.

## Estimated complexity

medium. There are 4 tables, 4 models, 4 factories with interdependent consistent states, 1 support class and relation additions to 2 existing models. The spec is detailed, so the work is mostly mechanical. Risk is concentrated in number generation, factory consistency and cents arithmetic.
