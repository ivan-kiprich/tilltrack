# Development: Phase 1.6 Sales (backend + DB files)

Created: 4 migrations (sales, sale_items, sale_refunds, sale_refund_items; timestamps 2026_10_20_233254-58), models Sale/SaleItem/SaleRefund/SaleRefundItem, 4 factories, app/Support/Money.php.
Modified: AppServiceProvider (morph map +sale, +sale_refund), User (sales, voidedSales), Product (saleItems), tests/Feature/Models/MorphMapTest.php (6 aliases).

Decisions: number assigned in Sale::created (forceFill + saveQuietly), nullable unique; profit accessor uses Money cents and the refunds relation (lazy loads if not eager-loaded; no preventLazyLoading in app); Money::toCents rejects non 2-decimal input; factories are side-effect free; SaleItem/SaleRefundItem factories derive snapshots in afterMaking only when attributes are not given; fillable follows D-7 (number excluded).

Lint: pint clean, phpstan 0 errors. Full suite: 148 passed, 3 skipped. A temporary smoke test (deleted) verified number, withItems, refund item/sale consistency, voided, countable, profit.
No inertia contract (no HTTP). Migrations are fully specified; nothing deferred to the database phase except running migrate.
