# Business Analysis: Phase 1.5 Stock

> Written by the orchestrator from the business-analyst report (the agent has no Write tool).

## Executive summary

We are adding the database layer for stock tracking: `stock_receipts` (one delivery, US-3.1) and `stock_movements` (an append-only ledger of every quantity change, US-3.3), with their models, factories and tests. We are also adding the relations deferred from 1.2 and 1.4, and an enforced polymorphic morph map. These are the foundations for `ChangeStock` (4.1), Receive Stock (4.2), Adjustments (4.3), History (4.4) and Sales (1.6/5.x). Business logic (locking, the non-negative guard, the type/reference/reason invariants) belongs to 4.1 and is out of scope here.

## Sources

| ID  | Source                                                                                                                                            |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| S1  | `docs/plans/phase-1-5-stock/_brief.md`                                                                                                            |
| S2  | `docs/project-phases.md` L129-161 (Phase 1.5)                                                                                                     |
| S3  | `docs/project-phases.md` L11-24 (Architecture), L41-51 (Phase 1 conventions), L248-256 (Phase 1 Tests)                                            |
| S4  | `docs/project-phases.md` downstream consumers: L295 (2.4), L383-399 (3.2/3.3), L434 (3.5), L457-499 (4.1-4.4), L511 (5.1), L596-614 (void/refund) |
| S5  | `docs/user-stories.md` US-3.1, US-3.2, US-3.3                                                                                                     |
| S6  | `docs/plans/phase-1-2-users-extension/_brief.md` L16 (User relations deferred), `docs/plans/phase-1-4-products/01-business-analysis.md` D-1       |
| S7  | Codebase scan                                                                                                                                     |

## Functional requirements

| #    | Requirement                                                                                                                                                                                                                                                                                                                                                                                                                                                                          | Source     | Codebase status                                                                          |
| ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------- | ---------------------------------------------------------------------------------------- |
| FR-1 | `stock_receipts`: id; user_id FK→users restrictOnDelete; note string(255) nullable; received_at dateTime indexed; timestamps.                                                                                                                                                                                                                                                                                                                                                        | S2         | New                                                                                      |
| FR-2 | `stock_movements`: id; product_id FK→products restrictOnDelete; user_id FK→users nullable nullOnDelete; type string(20) with comment `initial, stock_in, sale, void, refund, adjustment, import`; quantity_change integer (signed); quantity_after unsignedInteger; reason string(30) nullable with comment `damaged, lost_stolen, count_correction, other`; note string(255) nullable; nullableMorphs('reference'); timestamps; index (product_id, created_at). No DB enum columns. | S2, S3     | New. The receipts migration sorts before the movements migration.                        |
| FR-3 | `StockReceipt`: belongsTo User; `stockMovements()` morphMany StockMovement as `reference`; received_at cast datetime. `StockMovement`: belongsTo Product, belongsTo User (nullable), morphTo `reference`; casts type→StockMovementType, reason→StockAdjustmentReason (nullable), integer casts.                                                                                                                                                                                      | S2         | Enums exist in `app/Enums/`                                                              |
| FR-4 | `Product::stockMovements()` HasMany. `User::stockMovements()` HasMany.                                                                                                                                                                                                                                                                                                                                                                                                               | S2, S6     | **C-2**: `User::stockMovements()` does not exist (deferred in 1.2), so it must be added. |
| FR-5 | `Relation::enforceMorphMap` in `AppServiceProvider::boot`, with `stock_receipt` => StockReceipt. `sale`/`sale_refund` are added in 1.6.                                                                                                                                                                                                                                                                                                                                              | S1, S2     | **C-1**: enforcement is global, so `user` must be mapped too.                            |
| FR-6 | Factories: `StockReceiptFactory` (user, optional note, received_at in the recent past). `StockMovementFactory` (product, user, a consistent type/change/after combination) with states `initial()`, `stockIn(?StockReceipt)` (reference = receipt), `adjustment(?reason)`, `import()`, a negative-change state, and `withoutUser()`. Sale/void/refund states come in 1.6.                                                                                                            | S1, S3     | Pattern: `ProductFactory.php`                                                            |
| FR-7 | Tests (Pest, `tests/Feature/Models/`): schema, FKs, relations, morph alias stored and resolvable, FK restrict on product force delete, factory states valid.                                                                                                                                                                                                                                                                                                                         | S1, S3, S6 | Pattern: `tests/Feature/Models/ProductTest.php`                                          |

Out of scope: `ChangeStock` + `InsufficientStockException` (4.1), Filament (4.2-4.4), policies (2.4), sales tables and their morph aliases (1.6), DemoSeeder (1.8), `User::sales()` (1.6).

## Resolved decisions (auto mode defaults)

- **D-1 (C-1):** map `user` => User. This is required because spatie HasRoles `roles()` morphToMany calls `User::getMorphClass()`, which throws `ClassMorphViolationException` when the map is enforced; `UserFactory::withRole()` → `syncRoles` would break. Also map `product` and `category` now, for activity_log subjects from 3.2. Add an idempotent data migration that converts FQCN `App\Models\User` → `user` in `model_has_roles`, `model_has_permissions` and `activity_log` (subject_type/causer_type).
- **D-2 (C-2):** add `User::stockMovements()`, plus `User::stockReceipts()` for symmetry (recommended).
- **D-3:** `StockMovement::product()` uses `withTrashed()`, because history for archived products must stay visible.
- **D-4:** there is no model-level immutability guard in 1.5. Append-only is enforced by the absence of UI (S2 L158), by policies (2.4), and by `ChangeStock` being the only writer (4.1).
- **D-5:** indexes. The composite (product_id, created_at) covers the product_id FK. Add an explicit `user_id` index on both tables (1.4 precedent). nullableMorphs creates the (reference_type, reference_id) index.
- **D-6:** DB comments are written with `->comment()`, but tests do not assert them (SQLite doesn't store comments).
- **D-7:** `StockMovement` is fillable for all ledger columns. `StockReceipt` is fillable for user_id, note and received_at.

## Non-functional requirements

- Performance: per-product history newest first is covered by (product_id, created_at). The volume is small.
- Integrity: the ledger is append-only. Product hard-delete is blocked by FK restrict. Movements survive user deletion (nullOnDelete). Receipts block user deletion (restrict); users are deactivated, not deleted.
- The morph map keeps FQCNs out of the DB.
- Portability: SQLite doesn't enforce UNSIGNED, and column comments can't be tested on SQLite.
- Static analysis: PHPStan generics on relations, `@property` docblocks, `declare(strict_types=1)`, `final`, `#[Fillable]`, `casts()`, Pint. There is no `.ai/rules` directory.

## User stories (Gherkin)

### Story 1: Record a delivery header (US-3.1)

- Given the migrations ran, When I inspect `stock_receipts`, Then it has id, user_id (FK restrict), note (nullable, 255), received_at (indexed), timestamps.
- Given a receipt by user U, Then `$receipt->user` is U and `received_at` is a Carbon instance.
- Given U has a receipt, When U is deleted, Then QueryException is thrown.

### Story 2: Every stock change is a ledger row (US-3.3, US-3.2)

- Given a movement with type `adjustment`, change -3, after 7, reason `damaged`, When it is reloaded, Then the enums and integers read back exactly.
- Given a movement without a reason, Then reason is null.
- Given movements for products A and B, Then `$a->stockMovements` contains only A's rows.
- Given movements by user U, When U is deleted, Then the movements remain with user_id null.

### Story 3: Movements reference their source by a stable alias

- Given a stock_in movement referencing receipt R, Then reference_type = 'stock_receipt', `$movement->reference` is R, and `$r->stockMovements` contains it.
- Given no reference, Then `reference` is null.
- Given an unmapped class as the reference, Then ClassMorphViolationException is thrown.
- Given the map is enforced, When `User::factory()->owner()->create()` runs, Then the role is assigned with model_type = 'user'.

### Story 4: Products with history cannot be erased

- Given P has a movement, When P is force-deleted, Then QueryException is thrown.
- Given P has a movement, When P is archived, Then it succeeds and `$movement->product` still loads P.

### Story 5: Factories produce consistent scenarios

- Each state and the default create a valid record. stockIn has a receipt reference. adjustment has a reason; the other states don't. quantity_after >= 0.

## Data model sketch

- stock_receipts: id; user_id → users (restrict, indexed); note?; received_at (indexed); timestamps.
- stock_movements: id; product_id → products (restrict); user_id? → users (nullOnDelete, indexed); type; quantity_change; quantity_after; reason?; note?; reference morphs; timestamps; index(product_id, created_at).
- Morph map: user, product, category, stock_receipt (now); sale, sale_refund (1.6).
- Invariants owned by 4.1: quantity_after = previous quantity + change ≥ 0; reason only on adjustment; reference by type.

## API contract sketch

There are no HTTP endpoints. Model API: `StockReceipt::user()`, `::stockMovements()`; `StockMovement::product()`, `::user()`, `::reference()`; `Product::stockMovements()`; `User::stockMovements()`, `User::stockReceipts()`.

## Codebase context

| Area              | Location                                                          |
| ----------------- | ----------------------------------------------------------------- |
| Model pattern     | `app/Models/Product.php`                                          |
| Models to extend  | `app/Models/Product.php`, `app/Models/User.php`                   |
| Provider          | `app/Providers/AppServiceProvider.php` (`configureDefaults()`)    |
| Enums             | `app/Enums/StockMovementType.php`, `StockAdjustmentReason.php`    |
| Migration pattern | `database/migrations/2026_09_30_101813_create_products_table.php` |
| Factory pattern   | `database/factories/ProductFactory.php`, `UserFactory.php`        |
| Test pattern      | `tests/Feature/Models/ProductTest.php`                            |

## Conflicts and gaps

- C-1: "register only stock_receipt" vs a global enforced map → D-1.
- C-2: User::stockMovements() is missing → D-2.
- C-3 (downstream): 3.3's "force-delete a product with its initial movements" must delete the movements explicitly (FK restrict).
- G-1: The per-line purchase price change isn't stored on the movement; activity_log covers it.
- G-2: "Before quantity" is derived as after - change.
- G-3: The starter-kit delete-account flow may fail for a user with receipts (restrict). Low impact.

## Edge cases

E-1 unmapped reference → exception; E-2 existing FQCN role rows → data migration; E-3 negative quantity_after on SQLite; E-4 archived product movement; E-5 force-delete restrict; E-6 user delete with receipts/movements; E-7 invalid enum string → ValueError; E-8 same-second ordering (tie-break by id in 4.4); E-9 concurrency → 4.1; E-10 a missing reference resolves to null.

## Estimated complexity

small (medium risk because of the global morph map).
