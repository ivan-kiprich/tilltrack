# Brief: phase-1-5-stock

Original request: implement Phase 1.6 from @docs/project-phases.md

Phase 1.6 (Sales) depends on Phase 1.5 (Stock), which isn't implemented yet. The user decided to run **Phase 1.5 only** in this pipeline run (auto mode: the development plan is auto-approved). Phase 1.6 follows in a separate run.

## Scope

Implement **Phase 1.5: Stock** exactly as specified in `docs/project-phases.md` (section "Phase 1.5: Stock", lines ~129-161), following the Phase 1 general conventions (lines ~41-51).

- Migrations `stock_receipts` and `stock_movements` (column types, DB comments, FK actions, `nullableMorphs('reference')`, index on (`product_id`, `created_at`))
- Models `StockReceipt` and `StockMovement` with relations and enum casts (`StockMovementType`, `StockAdjustmentReason`)
- `Product::stockMovements()` (deferred from 1.4); verify the existing `User::stockMovements()` from 1.2 resolves
- `Relation::enforceMorphMap` in `AppServiceProvider`. Register only `stock_receipt` now (`sale` and `sale_refund` are added in Phase 1.6 when those classes exist)
- Factories `StockReceiptFactory` and `StockMovementFactory` (useful states, e.g. per movement type)
- Tests: factories valid, relations, morph alias stored and resolvable, FK restrict on product delete

Out of scope: `ChangeStock` action (Phase 4.1), Filament UI, sales tables (Phase 1.6).
