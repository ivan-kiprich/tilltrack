# Database Phase: Products (1.4)

Verified on throwaway SQLite (scratchpad), no code changes.

- migrate: success. Columns: category_id NN FK->categories restrict; name varchar NN idx; sku varchar null unique; purchase/selling_price decimal(10,2) NN; quantity uint NN default 0 idx; low_stock_threshold usmallint null; timestamps; deleted_at.
- Category delete blocked with active and soft-deleted product; duplicate sku blocked; multiple null skus OK.
- lowStock()/outOfStock() scopes return expected rows (default 5, per-product threshold incl. 0).
- All factory states/combos valid.
- rollback --step=1 and re-migrate: success.
