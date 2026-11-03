# Brief

Implement **Phase 1.4: Products** from `docs/project-phases.md` (lines 100-124).

Original request: "read phase 1.4 from @docs/project-phases.md and work on it"

Scope per the phases doc:

- Table `products`: `category_id` (FK → categories, restrictOnDelete), `name` string(150) indexed, `sku` string(64) nullable unique, `purchase_price` / `selling_price` decimal(10,2), `quantity` unsignedInteger default 0 indexed, `low_stock_threshold` unsignedSmallInteger nullable, timestamps, softDeletes (= "archived").
- Model `Product`: SoftDeletes; belongsTo Category; hasMany StockMovement and SaleItem; add `Category::products()` (deferred from 1.3); `effectiveLowStockThreshold(): int`; `isLowStock()` / `isOutOfStock()`; scopes `lowStock()` / `outOfStock()` comparing against `COALESCE(low_stock_threshold, ?)` with the global setting bound.
- `ProductFactory` states: `lowStock()`, `outOfStock()`, `withThreshold(int)`, `withSku()`.
- Phase 1 test list items that belong here: "Deleting a category that has products throws (FK restrict)"; `effectiveLowStockThreshold()` override vs global; `lowStock()` (quantity ≤ threshold and > 0) and `outOfStock()` (quantity = 0) scopes.

Context and known dependencies (for BA to resolve):

- Phases 1.2 and 1.3 are merged into main. Precedent from both: relations to models that don't exist yet are deferred to the phase that creates the model (StockMovement = 1.5, SaleItem = 1.6).
- The global low-stock threshold lives in `ShopSettings::low_stock_threshold` (Phase 1.7, default 5, package not installed yet).
- Money architecture: `decimal(10,2)` + `decimal:2` casts; PHP arithmetic via `App\Support\Money` (integer cents) — `Money` does not exist yet (Phase 1 test list has a unit test for it).
- `quantity` is changed only via `ChangeStock` (Phase 4.1).
- Categories are nested (Phase 1.3): filters include descendants via `Category::selfAndDescendantIds()`; products may sit at any level.

## Decisions (user, after business analysis) — binding

1. **Global threshold via a config seam:** one method reads a config value (default 5, read fresh on every call, overridable in tests). Phase 1.7 swaps that one seam to `ShopSettings`. No new dependency.
2. **Stock-status rules:** low = `0 < quantity <= effective threshold`; out = `quantity = 0`; low and out are mutually exclusive. The effective threshold is the product override when not null (an override of `0` is a real value that disables low warnings; it does NOT fall back to global), otherwise the global value. "Needs restock" counts = low + out.
3. **`quantity` is NOT fillable** on `Product` (only `ChangeStock` changes it; factories may still set it).

Carried over from the BA recommendations (precedent from 1.2/1.3):

- `hasMany StockMovement` deferred to Phase 1.5; `hasMany SaleItem` deferred to Phase 1.6. No stubs.
- `App\Support\Money` not needed in 1.4 (decimal:2 casts only); recommend it lands in Phase 1.6.
- No `LogsActivity` in 1.4 (Phase 3.2 adds it).
- Blank SKU is normalised to null. Do not put `purchase_price` in `$hidden`.
