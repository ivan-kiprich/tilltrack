# Security Review: Phase 1.6 Sales (sales, sale_items, sale_refunds, sale_refund_items, Money)

Files reviewed (re-read from disk): `app/Support/Money.php`, `app/Models/{Sale,SaleItem,SaleRefund,SaleRefundItem,User,Product}.php`, `app/Providers/AppServiceProvider.php`, the 4 migrations `2026_10_20_233254..58_*`, `database/factories/{Sale,SaleItem,SaleRefund,SaleRefundItem}Factory.php`, `tests/Unit/Support/MoneyTest.php`, `tests/Feature/Models/SaleTest.php`. I also checked how the framework handles the decimal cast (`HasAttributes::asDecimal`, which uses brick/math BigDecimal and never a float).

This phase adds no routes, controllers, Filament resources or other HTTP entry points. Nothing in it can be reached by a user yet. Most findings below are about the contract that the writers in 5.1, 5.4, 6.3 and 6.4 must follow.

## Summary

- Critical: 0
- High: 0
- Medium: 5 (written up as recommendations, not fixed; 2 of them carry over from 1.5)
- Out of scope (Low/Info): 7 (1 trivially safe Low hardening applied)

## Critical findings (FIXED)

None.

## High findings (FIXED)

None.

## Medium recommendations (NOT FIXED)

### 1. Financial and attribution columns are mass-assignable on all four sales models — app/Models/Sale.php:48-58, SaleItem.php:33-43, SaleRefund.php:32, SaleRefundItem.php:27-34

**Issue:** The fillable lists include `Sale.user_id`, `status`, `total_amount`, `total_cost` and `voided_by`. `SaleItem.unit_price`, `unit_cost`, `line_total`, `line_cost` and `refunded_quantity` are fillable too, and so are `SaleRefund.user_id`, `amount` and `cost_amount`, and `SaleRefundItem.amount` and `cost_amount`. This follows the D-7 precedent, and `number` is correctly excluded (a test covers it). But if a future writer does something like `$sale->items()->create($line)` with request data, a Staff user can set their own unit price or line total, mark a line as already refunded, attribute a sale or refund to another user, or set a sale's status to `voided` so it drops out of `countable()` and the reports.
**Recommended fix:** In 5.1 RecordSale, the request should only accept `product_id`, `quantity` and `idempotency_key`. Price, cost and name snapshots, totals, `user_id` and `status` must be computed on the server from the locked `Product` row and `auth()->id()`. In 6.3 and 6.4, set `voided_by` and the refund's `user_id` from the authenticated actor. Consider moving these columns to `forceFill()` in the actions and removing them from `#[Fillable]` at that point. Add a feature test in 5.4 showing that a tampered `unit_price` or `total_amount` in the POST body is ignored.
**Why deferred:** No writer exists yet. This is the D-7 decision (BA OQ5), to be revisited in 5.1. It extends 1.5 Medium 2.

### 2. Cost and profit data can leak to Staff through default serialization — Sale `total_cost` and `profit`, SaleItem `unit_cost`/`line_cost`, SaleRefund and SaleRefundItem `cost_amount`, Product `purchase_price`

**Issue:** By design, the models have no `$hidden`. As a result, `toArray()` and JSON serialization include every cost column. Inertia props such as `'sale' => $sale->load('items')` in 5.4 (the `GET /sales/{sale}/done` page, which Staff see) would send unit costs, and with them the margin, to the browser. `profit` is not in `$appends`, which is correct.
**Recommended fix:** In 5.4 and any Staff-facing page, build props explicitly (a whitelisted array or an API Resource with an `$request->user()->isOwner()` gate). Never pass models or relations straight through. Add a test in 5.4 asserting that the Inertia props for a Staff user contain no `*cost*`, `purchase_price` or `profit` keys. Keep the 6.x Filament resources Owner-only through policies (2.4).
**Why deferred:** This is a presentation concern for 5.4 and 6.x. The BA records it explicitly (do not use `$hidden`, because the Owner needs these fields).

### 3. Idempotent replay could return another user's sale; key format is not validated — sales.idempotency_key (migration 233254:28), Sale.php:54

**Issue:** `idempotency_key` is globally unique and comes from the client (5.4 `POST /sales`). The plan for 5.1 is to "catch the unique violation and return the existing sale". If that lookup is done by key alone, any user who submits a key that already exists gets redirected to someone else's sale (an IDOR on `/sales/{sale}/done`). The key is also never checked against the original payload. Separately, uuid columns are `char(36)` on MySQL and SQLite but a native `uuid` type on PostgreSQL, so a key that isn't a valid uuid gives a DB error instead of a validation error.
**Recommended fix:** In 5.1, validate `idempotency_key` with the `uuid` rule. On a duplicate, look the sale up by `idempotency_key` and `user_id = auth()->id()`. If it belongs to another user, return 409 or 422. Optionally store a hash of the payload and reject a replay whose lines differ. Authorize `/sales/{sale}/done` so that Staff can only see their own recent sale.
**Why deferred:** It needs the 5.1 action and 5.4 routes, which don't exist yet.

### 4. Refund and void counters have no concurrency or DB-level guard — sale_items.refunded_quantity (migration 233255:32), sales.status

**Issue:** `refunded_quantity <= quantity`, Σ refund items = refund header, and "a partially refunded sale cannot be voided" are all enforced only by actions that haven't been written yet. `refundableQuantity()` clamps bad data to 0, which hides corruption instead of preventing it. Two concurrent refund requests, or a refund racing a void, can each read the same `refundableQuantity()` and both succeed. That refunds more money than was paid and puts the stock back twice. There is also no DB check that a refund item's `sale_item_id` belongs to the refund's `sale_id`.
**Recommended fix:** In 6.3 and 6.4, run inside `DB::transaction()`, do `Sale::lockForUpdate()` on the sale and its `sale_items`, re-read the counters after taking the lock, and validate that every `sale_item_id` belongs to the locked sale. Optionally add `CHECK (refunded_quantity <= quantity)` on MySQL 8.0.16+ as a backstop. Add a test that a second refund exceeding the remaining quantity is rejected.
**Why deferred:** The invariants are explicitly assigned to the actions (BA "Invariants enforced by actions"), and no action exists in this phase.

### 5. Carry-over from 1.5 (still open): morph type mass-assignable on StockMovement; sales deletable with orphaned ledger rows — app/Models/StockMovement.php (unchanged), migration 233255:18-21

**Issue:** (a) 1.5 Medium 1 has not been fixed: `StockMovement.reference_type` is still fillable, and on read it falls back to instantiating whatever class name is stored. Sale and SaleRefund are now the main morph targets, so the 5.1 and 6.x writers will be the first real writers of `reference_*`. (b) Deleting a sale that has no refunds cascades to `sale_items`, but its `stock_movements` (morph, no FK) are left orphaned. Filament's generated resources include `DeleteAction` and `DeleteBulkAction` by default, so in 6.x an Owner could make sales history and the stock ledger disagree with one click.
**Recommended fix:** (a) As in 1.5: set references only through `reference()->associate($sale)`, or add a mutator that rejects types missing from the map. Never take the type from input. (b) In 2.4, `SalePolicy`, `SaleItemPolicy` and `SaleRefundPolicy` should return false for `delete`, `forceDelete` and `deleteAny`. Remove delete actions from the 6.x resources. Sales are voided, never deleted (US-4.4).
**Why deferred:** This belongs to the 2.4 policies and the 4.1/5.1 writer design. Nothing reachable today exploits it.

## Out of scope (Low/Info)

- **Money parsing hardening (Low, FIXED because it was trivially safe):**
    - Before: `Money::toCents` used `$` without the `D` modifier, so `"12.50\n"` was accepted.
    - Before: an integer part too large for 64 bits saturated in PHP's `(int)` cast. The `* 100` then produced a float, so the call ended in a `TypeError` (strict_types return check) instead of the documented `InvalidArgumentException`. That failed closed and never returned a wrong value, but it would have surfaced as a 500 error instead of a validation error.
    - Fix: the regex is now `/^(-?)(\d{1,15})(?:\.(\d{1,2}))?$/D`. 15 integer digits can never overflow, and the cap is still well above decimal(10,2) and any realistic report aggregate.
    - Test: two invalid datasets were added (`"1.00\n"` and a 16-digit integer part) in `tests/Unit/Support/MoneyTest.php:39`. The orchestrator should run that file.
    - Files changed: `app/Support/Money.php:17-23`.
- **`fromCents(PHP_INT_MIN)` (Info):** `abs()` returns a float, so `intdiv` throws a `TypeError`. This can't happen with bounded DB values.
- **Sale number (Info):** The number is derived from the auto-increment id in `created` and saved with `saveQuietly`. It is unique and has no race, and it can't be mass-assigned. If the update fails outside a transaction, the sale keeps `number = NULL`, which the nullable unique index allows. 5.1 must wrap the create in `DB::transaction()`, which the BA already notes. Numbers are sequential and so reveal sales volume. That is acceptable for an internal POS.
- **`voided_by` nullOnDelete (Low):** If the voiding user is hard-deleted, the record of who voided the sale is lost. Users with sales or refunds are already protected by restrict. Same as G-3 in 1.5: disable or guard the starter-kit account deletion (`ProfileController::destroy`) in Phase 2.
- **Profit accessor (Info):** The accessor reads the cached `refunds` relation, so the value can be stale right after a refund is added in the same request. That is a correctness issue, not a security one. 6.4 should `refresh()` or `load('refunds')` before reporting. Lists must eager-load `refunds` (performance and DoS).
- **No activity log on sales models (Info):** Void and refund events must be logged manually in 6.3 and 6.4, as planned (BA C-6). The logged properties must not include Staff PII beyond what's needed.
- **Tests use float `number_format` as the oracle (Info):** `SaleTest.php:133,136,270`. The values are small and exact, so it's fine for tests. Don't copy the pattern into production code.

Checked and clean:

- Mass assignment: every touched model uses an explicit `#[Fillable]`, and there is no `$guarded = []`. `Sale.number` and `Product.quantity` are not fillable.
- `User` still hides `password`, `two_factor_*` and `remember_token`. The new relations don't change what gets serialized.
- There are no raw queries (`DB::raw`, `whereRaw`, `DB::statement`), no deserialization and no outbound requests (A03, A08, A10).
- The enforced morph map gains `sale` and `sale_refund`, and the existing aliases are unchanged. Writes through Eloquent relations store aliases.
- The `decimal:2` cast uses brick/math (no floats), and all PHP money arithmetic in the models and factories uses integer cents.
- FKs: user restrict, product restrict, refund-to-sale restrict and refund-item-to-sale-item restrict all preserve the financial history.
- `.env`, `.env.backup` and `.env.production` are gitignored, and there are no hardcoded credentials. There are no dependency changes, so A06 doesn't apply.
- Tests don't rely on insecure behavior.
