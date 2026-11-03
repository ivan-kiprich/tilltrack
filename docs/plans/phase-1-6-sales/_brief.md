# Brief: phase-1-6-sales

Original request: implement Phase 1.6 from @docs/project-phases.md

Implement **Phase 1.6: Sales** exactly as specified in `docs/project-phases.md` (section "Phase 1.6: Sales", lines ~163-231), following the Phase 1 general conventions (lines ~41-51) and the Money architecture decision (line ~23).

## Scope

- Migrations `sales`, `sale_items`, `sale_refunds`, `sale_refund_items` (types, DB comments, FK actions, indexes per spec)
- Models `Sale`, `SaleItem`, `SaleRefund`, `SaleRefundItem` with relations, casts (SaleStatus, decimal:2), `Sale::profit()` accessor (total_amount − total_cost − refunds' (amount − cost_amount)), `Sale::countable()` scope, `SaleItem::refundableQuantity()`
- `Sale::stockMovements()` morphMany (as `reference`); `SaleRefund::stockMovements()` likewise (refund movements reference a SaleRefund)
- Add `sale` and `sale_refund` aliases to `AppServiceProvider::configureMorphMap()` (Phase 1.5 enforced map: user, product, category, stock_receipt)
- `Product::saleItems()`; `User::sales()` (deferred from 1.2; verify it is absent and add it, plus a voided-by inverse if useful)
- `App\Support\Money` (integer-cents arithmetic, no bcmath): at least `toCents(string): int` and `fromCents(int): string`
- Sale `number` (`S-000123`) generated from id after insert
- Factories: `SaleFactory` (states `voided()`, `soldAt(Carbon)`, `withItems(int)`; totals consistent with items), `SaleItemFactory`, `SaleRefundFactory`, `SaleRefundItemFactory`
- Tests incl. Phase 1 test items relevant here: factories/states valid, soft-deleted product still loads via `SaleItem::product`, `Money::toCents('12.50') === 1250` / `Money::fromCents(1250) === '12.50'` unit test

## Context from Phase 1.5 (commit 742697f)

- Morph map is enforced app-wide in `app/Providers/AppServiceProvider.php::configureMorphMap()`.
- Security recommendation (Medium, deferred): set morph references via `reference()->associate()` rather than mass-assigning `reference_type`.
- Default `php` is 7.4; use `/usr/bin/php8.5` (with `XDEBUG_MODE=off` except coverage).

Out of scope: `RecordSale`, `VoidSale`, `RefundSale` actions (5.1, 6.3, 6.4), `ChangeStock` (4.1), Filament/Inertia UI, seeders (1.8).
