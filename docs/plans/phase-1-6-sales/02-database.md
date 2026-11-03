# Database phase: phase-1-6-sales

> Written by the orchestrator from the artisan-specialist report.

No defects were found and no files were changed. All commands ran with `XDEBUG_MODE=off /usr/bin/php8.5`.

- **Spec review:** all four migrations match Phase 1.6 for column types, nullability, defaults, FK actions and indexes. `sales.number` is nullable and unique, which is intentional because the number is set after insert. The status column comment is present.
- **`migrate`:** applied all 4 migrations. `db:table` confirmed:
    - **`sales`:** unique `number` and `idempotency_key` (char(36)); indexes on `status`, `sold_at`, `user_id` and `voided_by`. The `user_id` FK restricts on delete; the `voided_by` FK sets null.
    - **`sale_items`:** the `sale_id` FK cascades and the `product_id` FK restricts. `refunded_quantity` defaults to 0.
    - **`sale_refunds`:** the `sale_id` and `user_id` FKs restrict. `refunded_at` is indexed.
    - **`sale_refund_items`:** the `sale_refund_id` FK cascades and the `sale_item_id` FK restricts. `returned_to_stock` defaults to 1.
- **`migrate:rollback --step=4`, then `migrate`:** both succeeded.
- **Smoke test (rolled back afterwards):**
    - `withItems(3)` produced `number` S-000001, and its totals equal the sums of the item lines.
    - `voided()` sets the status, `voided_at` and `voided_by`.
    - The refund factories work.
    - Stock movements store `reference_type` as `sale` and `sale_refund`.

Open issues for QA: none.
