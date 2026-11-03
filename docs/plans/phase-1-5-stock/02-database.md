# Database phase: phase-1-5-stock

> Written by the orchestrator from the artisan-specialist report.

No defects were found and no files were changed. All commands ran with `XDEBUG_MODE=off /usr/bin/php8.5`.

- **`migrate`:** applied 5 migrations. The 1.3 and 1.4 migrations were still pending on the local DB, so they were applied together with 220147, 220148 and 220149.
- **`migrate:rollback --step=3`, then `migrate`:** both succeeded.
- **`stock_movements`:**
    - **Columns:** `product_id` bigint unsigned; `user_id` bigint unsigned, nullable; `type` varchar(20); `quantity_change` int; `quantity_after` int unsigned; `reason` varchar(30), nullable; `note` varchar(255), nullable; `reference_type` and `reference_id`, nullable.
    - **Indexes:** `(product_id, created_at)`, `user_id`, and the morph index `(reference_type, reference_id)`.
    - **Foreign keys:** `product_id` is restrict on delete; `user_id` is set null on delete.
- **`stock_receipts`:** `user_id` is not null, with an index and restrict on delete. `received_at` is a datetime with an index. `note` is varchar(255), nullable.
- **Data migration 220149:** the role and activity tables were empty, so there was no real data to convert. A rolled-back transaction test converted `App\Models\User` to `user`. Running `up()` a second time changed nothing, so it is idempotent. `down()` restored the class name.
- **Factory smoke test:** every `StockMovementFactory` state was created and then rolled back. `stockIn` and `withoutUser` stored `reference_type = stock_receipt`.

## Open issues for QA

- The factory's default `afterMaking` hook creates a persisted `StockReceipt` even when you only call `make()`.
- The default and `adjustment` states set `quantity_after` arbitrarily, so tests that check balances must set it explicitly.
- `artisan tinker <file>` hangs; use `--execute` instead.
