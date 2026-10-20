# Development (backend): Phase 1.5 Stock

Created: migrations 2026_10_20_220147 (stock_receipts), 220148 (stock_movements), 220149 (morph alias data migration); models StockReceipt, StockMovement; factories StockReceiptFactory, StockMovementFactory.
Modified: AppServiceProvider (configureMorphMap, enforced), Product (stockMovements), User (stockMovements, stockReceipts).
Deviations: migration timestamps are artisan-generated (2026_10_20_*), data migration also covers notifications.notifiable_type. StockIn factory creates its receipt in afterMaking when none given. Default php is 7.4; used /usr/bin/php8.5.
Results: pint passed, phpstan 0 errors, full suite 125 passed / 3 skipped.
