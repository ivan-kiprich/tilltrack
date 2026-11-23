# Project Phases & Task List

Implementation plan for the **Simple Inventory & Sales Tracker**, based on `docs/project-description.md` and `docs/user-stories.md`. Phases and tasks are numbered (e.g. "Phase 5.3") so they can be handed to an AI agent by reference.

**Status legend:** ✅ Done · 🟡 Partially done · ⬜ To do

Status was checked against the codebase on 2026-09-28 (commit `25d2e73`).

---

## Architecture Decisions

| Area                       | Decision                                                                                                                                                                                  |
| -------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Framework                  | Laravel 13, PHP 8.5, MySQL (tests: SQLite in-memory, `RefreshDatabase`)                                                                                                                   |
| Owner back office          | **Filament 4 panel** at `/admin`, Owner only. Covers products, categories, stock, sales history, void/refund, dashboard, users and settings.                                              |
| Counter UI (Owner + Staff) | **Inertia v3 + React** (existing starter kit). Covers the New Sale screen, sale confirmation and product lookup. Pages are built as **Laravel controllers + Inertia pages**.              |
| Authentication             | Existing **Fortify** + Inertia auth pages (login, forgot/reset password). Filament uses the same `web` guard and does **not** register its own login page.                                |
| Roles                      | `spatie/laravel-permission` (installed). Two roles, `owner` and `staff`, backed by the PHP enum `App\Enums\Role`. Access is enforced by policies and middleware.                          |
| Audit                      | `spatie/laravel-activitylog` (installed) for audit of price, product, user and sale changes. Stock history lives in its own `stock_movements` table.                                      |
| Import                     | `spatie/simple-excel` (installed) reads `.xlsx` and `.csv` files.                                                                                                                         |
| Settings                   | `spatie/laravel-settings` + `filament/spatie-laravel-settings-plugin:^4.0`. **Approved; to be installed in Phase 1.7.**                                                                   |
| Money                      | `decimal(10,2)` columns with `decimal:2` casts. PHP arithmetic goes through integer cents via `App\Support\Money` (no bcmath extension available). SQL aggregates on DECIMAL are exact.   |
| Stock integrity            | Every quantity change goes through a single `App\Actions\Stock\ChangeStock` action. It locks the row (`lockForUpdate`) inside a DB transaction and always writes a `stock_movements` row. |

---

## Current State (already in the codebase)

- ✅ Laravel 13 + React/Inertia starter kit with Fortify: login, logout, forgot/reset password, email verification, profile edit, password change, appearance settings
- ✅ Starter-kit tests: `tests/Feature/Auth/*`, `tests/Feature/Settings/*`, `tests/Feature/DashboardTest.php`
- ✅ `filament/filament` ^4.0 installed. Owner panel at `/admin` (Phases 2.4, 2.5).
- ✅ `spatie/laravel-permission` installed; migration `2026_09_28_000622_create_permission_tables.php` exists (`teams` = false)
- ✅ `spatie/laravel-activitylog` installed; migration `2026_09_28_000827_create_activity_log_table.php` exists
- ✅ `spatie/simple-excel` installed
- ⬜ No domain models, migrations, enums, policies or Filament resources yet
- ✅ Public registration and email verification are disabled (Phase 2.1).

---

## Phase 1: Database Structure

Models, migrations, factories, enums and seeders for all stories. **Every table needs a model + factory.** Use `php artisan make:model -mf --no-interaction`.

**General conventions**

- `id()` big-int primary keys, `foreignId()->constrained()` with explicit `restrictOnDelete()` / `cascadeOnDelete()` as noted
- Money: `decimal(10, 2)` with `'decimal:2'` casts
- Quantities: `unsignedInteger` (signed `integer` for `quantity_change`)
- Status/type columns: `string` with a DB comment listing the initial values, backed by a PHP enum cast (**no DB enum columns**)
- No tables named `users` (extend it instead), `jobs`, `imports`, `exports`, `settings` (taken by spatie/laravel-settings), `notifications`, `media`
- No file uploads are required by the stories, so `spatie/laravel-medialibrary` is **not** needed. Import files are processed once and not kept.

### Phase 1.1: PHP Enums ✅

Create in `app/Enums/` (TitleCase keys, string-backed, with a `label()` method):

| Enum                    | Values                                                                                                                                                 |
| ----------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `Role`                  | `Owner = 'owner'`, `Staff = 'staff'`                                                                                                                   |
| `SaleStatus`            | `Completed = 'completed'`, `PartiallyRefunded = 'partially_refunded'`, `Refunded = 'refunded'`, `Voided = 'voided'`                                    |
| `StockMovementType`     | `Initial = 'initial'`, `StockIn = 'stock_in'`, `Sale = 'sale'`, `Void = 'void'`, `Refund = 'refund'`, `Adjustment = 'adjustment'`, `Import = 'import'` |
| `StockAdjustmentReason` | `Damaged = 'damaged'`, `LostStolen = 'lost_stolen'`, `CountCorrection = 'count_correction'`, `Other = 'other'`                                         |

Filament-facing enums (`SaleStatus`, `StockMovementType`, `StockAdjustmentReason`) implement `HasLabel` and `HasColor`.

### Phase 1.2: Users Extension ✅

Migration `add_is_active_to_users_table`:

| Column      | Type                             | Notes                                    |
| ----------- | -------------------------------- | ---------------------------------------- |
| `is_active` | boolean, default `true`, indexed | Deactivated users cannot log in (US-1.3) |

Model `User`:

- Add the `HasRoles` trait (spatie) and `is_active` to fillable/casts
- Add helpers `isOwner(): bool` and `isStaff(): bool`
- Add relations `sales()` and `stockMovements()`

`UserFactory`:

- States `owner()`, `staff()` (assign the role in `afterCreating`) and `inactive()`
- Default `email_verified_at = now()`

### Phase 1.3: Categories ✅

Table `categories`:

| Column      | Type                                                          | Notes                        |
| ----------- | ------------------------------------------------------------- | ---------------------------- |
| `id`        | id                                                            |                              |
| `parent_id` | foreignId → categories, nullable, indexed, `restrictOnDelete` | Nesting, max 3 levels        |
| `name`      | string(100), unique                                           | Unique across the whole tree |
| timestamps  |                                                               |                              |

Model `Category`:

- Relations: `parent()` BelongsTo, `children()` HasMany
- Scopes: `roots()` (where parent_id is null)
- Methods: `isRoot(): bool`, `level(): int`, `selfAndDescendantIds(): Collection<int>`
- Saving guard: rejects cycles and depth > 3, throws `CategoryHierarchyException`
- `hasMany(Product::class)` added in Phase 1.4

Factory: unique names; states `root()`, `childOf(Category)`

### Phase 1.4: Products ✅

Table `products`:

| Column                | Type                                       | Notes                                                                                                |
| --------------------- | ------------------------------------------ | ---------------------------------------------------------------------------------------------------- |
| `id`                  | id                                         |                                                                                                      |
| `category_id`         | foreignId → categories, `restrictOnDelete` |                                                                                                      |
| `name`                | string(150), indexed                       | Uniqueness within a category is enforced in validation (soft deletes make a DB unique index awkward) |
| `sku`                 | string(64), nullable, unique               | Used by import matching (US-2.7) and barcode lookup (US-8.2)                                         |
| `purchase_price`      | decimal(10,2)                              | Never exposed to Staff                                                                               |
| `selling_price`       | decimal(10,2)                              |                                                                                                      |
| `quantity`            | unsignedInteger, default 0, indexed        | Changed only via `ChangeStock`                                                                       |
| `low_stock_threshold` | unsignedSmallInteger, nullable             | `null` = use global setting (US-5.1)                                                                 |
| timestamps            |                                            |                                                                                                      |
| `deleted_at`          | softDeletes                                | **Soft delete = "archived"** (US-2.4)                                                                |

Model `Product`:

- `SoftDeletes`
- `belongsTo` Category (`hasMany` StockMovement is added in 1.5, `hasMany` SaleItem in 1.6)
- Add `Category::products()` (deferred from 1.3)
- `quantity` is not fillable (changed only via `ChangeStock`); blank `sku` is stored as null
- Global threshold is read by `Product::globalLowStockThreshold()` from `config('app.low_stock_threshold')` (default 5) until Phase 1.7
- Low = `0 < quantity <= effective threshold`; out = `quantity = 0`; a threshold of 0 disables low warnings
- `effectiveLowStockThreshold(): int`
- `isLowStock(): bool` / `isOutOfStock(): bool`
- Scopes `lowStock()` / `outOfStock()`, matching `isLowStock()` / `isOutOfStock()`

`ProductFactory` states: `lowStock()`, `outOfStock()`, `withThreshold(int)`, `withSku()`.

### Phase 1.5: Stock ✅

Table `stock_receipts` (one delivery, US-3.1):

| Column        | Type                                  | Notes                    |
| ------------- | ------------------------------------- | ------------------------ |
| `id`          | id                                    |                          |
| `user_id`     | foreignId → users, `restrictOnDelete` | Who received it          |
| `note`        | string(255), nullable                 | Supplier, invoice number |
| `received_at` | dateTime, indexed                     |                          |
| timestamps    |                                       |                          |

Table `stock_movements` (append-only ledger, US-3.3):

| Column                            | Type                                        | Notes                                                                                                 |
| --------------------------------- | ------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| `id`                              | id                                          |                                                                                                       |
| `product_id`                      | foreignId → products, `restrictOnDelete`    |                                                                                                       |
| `user_id`                         | foreignId → users, nullable, `nullOnDelete` |                                                                                                       |
| `type`                            | string(20)                                  | Comment: `initial, stock_in, sale, void, refund, adjustment, import` → `StockMovementType`            |
| `quantity_change`                 | integer (signed)                            |                                                                                                       |
| `quantity_after`                  | unsignedInteger                             |                                                                                                       |
| `reason`                          | string(30), nullable                        | Comment: `damaged, lost_stolen, count_correction, other` → `StockAdjustmentReason` (adjustments only) |
| `note`                            | string(255), nullable                       |                                                                                                       |
| `reference_type` / `reference_id` | `nullableMorphs('reference')`               | Points to a Sale, SaleRefund or StockReceipt                                                          |
| timestamps                        |                                             |                                                                                                       |
| index                             | (`product_id`, `created_at`)                |                                                                                                       |

Models:

- `StockReceipt`: `belongsTo` User; `morphMany` StockMovement as `reference`
- `StockMovement`: `belongsTo` Product and User; `morphTo` reference. Has no `update`/`delete` UI.
- Add `Product::stockMovements()` (deferred from 1.4)

Register a morph map in `AppServiceProvider` (`sale`, `sale_refund`, `stock_receipt`) via `Relation::enforceMorphMap`, so the DB does not store FQCNs.

### Phase 1.6: Sales ✅

Table `sales`:

| Column            | Type                                        | Notes                                                                     |
| ----------------- | ------------------------------------------- | ------------------------------------------------------------------------- |
| `id`              | id                                          |                                                                           |
| `number`          | string(20), unique                          | e.g. `S-000123`, generated from id after insert                           |
| `user_id`         | foreignId → users, `restrictOnDelete`       | Recorded by                                                               |
| `status`          | string(20), default `completed`, indexed    | Comment: `completed, partially_refunded, refunded, voided` → `SaleStatus` |
| `total_amount`    | decimal(10,2)                               | Sum of line totals                                                        |
| `total_cost`      | decimal(10,2)                               | Sum of line costs (for profit)                                            |
| `sold_at`         | dateTime, indexed                           |                                                                           |
| `idempotency_key` | uuid, unique                                | Prevents duplicate sales on double tap (US-4.2)                           |
| `voided_at`       | dateTime, nullable                          |                                                                           |
| `voided_by`       | foreignId → users, nullable, `nullOnDelete` |                                                                           |
| `void_reason`     | string(255), nullable                       |                                                                           |
| timestamps        |                                             |                                                                           |

Table `sale_items`:

| Column              | Type                                     | Notes                   |
| ------------------- | ---------------------------------------- | ----------------------- |
| `id`                | id                                       |                         |
| `sale_id`           | foreignId → sales, `cascadeOnDelete`     |                         |
| `product_id`        | foreignId → products, `restrictOnDelete` |                         |
| `product_name`      | string(150)                              | Snapshot                |
| `quantity`          | unsignedInteger                          |                         |
| `unit_price`        | decimal(10,2)                            | Selling price snapshot  |
| `unit_cost`         | decimal(10,2)                            | Purchase price snapshot |
| `line_total`        | decimal(10,2)                            |                         |
| `line_cost`         | decimal(10,2)                            |                         |
| `refunded_quantity` | unsignedInteger, default 0               |                         |
| timestamps          |                                          |                         |

Table `sale_refunds` (US-4.5):

| Column        | Type                                  | Notes                               |
| ------------- | ------------------------------------- | ----------------------------------- |
| `id`          | id                                    |                                     |
| `sale_id`     | foreignId → sales, `restrictOnDelete` |                                     |
| `user_id`     | foreignId → users, `restrictOnDelete` |                                     |
| `reason`      | string(255)                           |                                     |
| `amount`      | decimal(10,2)                         | Refunded revenue                    |
| `cost_amount` | decimal(10,2)                         | Refunded cost (profit deduction)    |
| `refunded_at` | dateTime, indexed                     | Refunds reduce figures on this date |
| timestamps    |                                       |                                     |

Table `sale_refund_items`:

| Column              | Type                                        | Notes |
| ------------------- | ------------------------------------------- | ----- |
| `id`                | id                                          |       |
| `sale_refund_id`    | foreignId → sale_refunds, `cascadeOnDelete` |       |
| `sale_item_id`      | foreignId → sale_items, `restrictOnDelete`  |       |
| `quantity`          | unsignedInteger                             |       |
| `amount`            | decimal(10,2)                               |       |
| `cost_amount`       | decimal(10,2)                               |       |
| `returned_to_stock` | boolean, default true                       |       |
| timestamps          |                                             |       |

Models:

- `Sale`: `belongsTo` User (`recordedBy`) and User (`voidedBy`); `hasMany` SaleItem and SaleRefund; `morphMany` StockMovement; `status` cast to `SaleStatus`; `profit()` accessor = `total_amount − total_cost − refunds`; scope `countable()` (excludes voided)
- `SaleItem`: `belongsTo` Sale and Product (`withTrashed()`); `refundableQuantity(): int`
- `SaleRefund` / `SaleRefundItem`: matching relations
- Add `Product::saleItems()` and `App\Support\Money` (deferred from 1.4)

Factories:

- `SaleFactory`: states `voided()`, `soldAt(Carbon)`, `withItems(int)`. The totals are consistent with the items.
- `SaleItemFactory`, `SaleRefundFactory`, `SaleRefundItemFactory`

### Phase 1.7: Settings Storage ✅

- Run `composer require spatie/laravel-settings filament/spatie-laravel-settings-plugin:"^4.0"` (approved), publish and run the package's `settings` table migration
- Settings class `App\Settings\ShopSettings`: `shop_name` (string), `currency` (string, ISO code, default `USD`), `timezone` (string, default `config('app.timezone')`), `low_stock_threshold` (int, default 5)
- Settings migration `database/settings/…_create_shop_settings.php` with the defaults
- Switch `Product::globalLowStockThreshold()` to `ShopSettings::low_stock_threshold` and remove `app.low_stock_threshold` from `config/app.php`

### Phase 1.8: Seeders ✅

| Seeder           | Purpose                                                                                                                                                |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `RoleSeeder`     | Creates the `owner` and `staff` roles (`firstOrCreate`, idempotent, safe for production)                                                               |
| `OwnerSeeder`    | Creates the first Owner from `OWNER_NAME` / `OWNER_EMAIL` / `OWNER_PASSWORD` env (skipped if the email exists)                                         |
| `CategorySeeder` | Chargers, Cables, Covers, Earphones, Screen Protectors, Power Banks, Accessories                                                                       |
| `DemoSeeder`     | **Local only:** 1 staff user, ~200 products (incl. some low/out of stock), 30 days of sales with a few voids and refunds, and matching stock movements |
| `DatabaseSeeder` | Calls Role → Owner → Category; calls Demo when `app()->isLocal()`. Replaces the "Test User" block.                                                     |

### Phase 1 Tests ✅

Covered by the per-model test files rather than a single `tests/Feature/Database/SchemaTest.php`:

- [x] Each factory (incl. all states) creates a valid record — `tests/Feature/Models/*Test.php` factory tests
- [x] `Product::effectiveLowStockThreshold()` returns the override when set, the global setting otherwise — `ProductTest.php`
- [x] `Product::lowStock()` scope returns products with quantity ≤ threshold and > 0; `outOfStock()` returns quantity = 0 — `ProductTest.php`
- [x] A soft-deleted product is excluded from default queries but still loads through `SaleItem::product` — `SaleTest.php`
- [x] Deleting a category that has products throws (FK restrict) — `ProductTest.php`
- [x] `DatabaseSeeder` runs twice without errors or duplicate roles/categories — `tests/Feature/Seeders/SeedersTest.php`
- [x] `Money::toCents('12.50') === 1250` and `Money::fromCents(1250) === '12.50'` (unit test) — `tests/Unit/Support/MoneyTest.php`

---

## Phase 2: Authentication, Roles & Foundations

### Phase 2.1: Disable Public Registration & Email Verification ✅

**Stories:** US-1.1

- Remove `Features::registration()` and `Features::emailVerification()` from `config/fortify.php`
- Remove `MustVerifyEmail` from `User`, the `verified` middleware from routes, and the register/verify Inertia pages and links
- ⚠️ `tests/Feature/Auth/RegistrationTest.php`, `EmailVerificationTest.php` and `VerificationNotificationTest.php` become obsolete. **Ask the user for approval before deleting them**, or rewrite them to assert the routes return 404.

**Tests** (`tests/Feature/Auth/RegistrationDisabledTest.php`):

- [x] `GET /register` returns 404
- [x] `POST /register` returns 404 and creates no user

### Phase 2.2: Login for Active Users with Role Redirect ✅

**Stories:** US-1.1. Login, throttling and remember-me already work (Fortify).

- Inactive users are rejected by a custom Fortify pipeline step (`App\Actions\Auth\AttemptToAuthenticateActiveUser`, via `Fortify::authenticateThrough`) instead of `Fortify::authenticateUsing()`, so the guard's timing protection and rehash-on-login are kept. Same generic error as a wrong password.
- Custom `LoginResponse`: intended URL first, else role home. Owner → `/admin` (Inertia hard visit), Staff and users without a role → `route('sales.create')`. Mapping lives in `App\Actions\Auth\ResolveHomeUrl`.
- `GET /dashboard` redirects by role in the same way (`DashboardRedirectController`, ignores the intended URL)
- Middleware `EnsureUserIsActive` in the `web` group logs out users deactivated mid-session. **Phase 2.5 must also add it to the Filament panel middleware.**
- Placeholder `GET /sales/new` (`sales.create`, "coming soon" page). **Phase 5.3 replaces it in place.**

**Tests** (`tests/Feature/Auth/AuthenticationTest.php`, `EnsureUserIsActiveTest.php`, `tests/Feature/DashboardTest.php`, `tests/Feature/Sales/SalesCreatePlaceholderTest.php`):

- [x] ✅ (existing) Users can log in and log out; wrong password is rejected; login is rate-limited
- [x] Owner is redirected to `/admin` after login
- [x] Staff is redirected to the New Sale page after login
- [x] Inactive user cannot log in and sees the generic credentials error
- [x] An authenticated user who becomes inactive is logged out on the next request
- [x] `/dashboard` redirects Owner → `/admin` and Staff → New Sale

### Phase 2.3: Password Reset ✅

**Stories:** US-1.2. Implemented by the starter kit; covered by `tests/Feature/Auth/PasswordResetTest.php`.

- [ ] ✅ Reset link screen renders; reset link is requested; reset screen renders; password is reset with a valid token
- [ ] Verify `config/auth.php` `passwords.users.expire` = 60 (already the default)

### Phase 2.4: Role Access Control ✅

**Stories:** US-1.4

- Middleware alias `role` (spatie `RoleMiddleware`) registered in `bootstrap/app.php`. Always pair it with `auth` (it returns 403, not a redirect, for guests).
- Policies for `Product`, `Category`, `Sale`, `StockMovement`, `StockReceipt`, `User`: role-only, deny by default, no `Gate::before`. Owner = all abilities, except: `StockMovement` can't be updated/deleted/restored/force-deleted by anyone; an Owner can't delete themselves or a user who has sales. Staff = `viewAny`/`view` on Product, `create` on Sale, and `view` only on Sales they recorded. Domain abilities (void, refund, import, stock) are added in their own phases.
- `User::canAccessPanel()` (implements `FilamentUser`) returns `isOwner() && is_active`
- Minimal Filament panel pulled forward from 2.5: `AdminPanelProvider` (path `/admin`, no `->login()`, default dashboard only), `EnsureUserIsActive` in the panel middleware (2.2 carry-over), and `App\Http\Middleware\AuthenticateAdminPanel` (guests → `route('login')`; registered with `isPersistent: true` so Livewire update requests re-check panel access)
- ⚠️ Not covered by policies: US-1.4 AC2 (no purchase price/profit for Staff) needs explicit field lists in 2.9, 5.2 and 5.4

**Tests** (`tests/Feature/Access/RoleAccessTest.php`, `PolicyTest.php`):

- [x] Staff gets 403 on `/admin`
- [x] Guest visiting `/admin` is redirected to the Fortify login
- [x] Owner can open `/admin`
- [x] Staff gets 403 on every Owner-only route (dataset `ownerOnlyRoutes`: a test-only `auth` + `role:owner` route and `/admin`; later phases append their routes)

### Phase 2.5: Filament Owner Panel Setup ✅

- ✅ Done in 2.4: panel at `/admin` without `->login()`, guest redirect to `route('login')`, `EnsureUserIsActive` in the panel middleware
- Brand name from `ShopSettings::shop_name` (read lazily at render time; falls back to `config('app.name')` if settings are missing); `->sidebarCollapsibleOnDesktop()`; sidebar navigation, `maxContentWidth(Width::Full)`, no SPA mode
- Navigation groups from `App\Enums\AdminNavigationGroup`: Sales, Inventory, Reports, Settings. Empty groups are hidden by Filament, so later resources must use this enum.
- "New Sale" (`sales.create`) is the first item in the Sales group **and** a topbar button (`TOPBAR_END` render hook, `resources/views/filament/hooks/new-sale-button.blade.php`), so it's one tap on phones (US-4.1)
- User menu: Profile → `profile.edit`; Logout → Fortify `POST logout` (lands on `/`). Filament `->profile()` is not enabled.
- Default currency for `->money()`: `Table::configureUsing` / `Schema::configureUsing` read `ShopSettings::currency` lazily (falls back to USD). No `Money` formatter needed.

**Tests** (`tests/Feature/Admin/PanelTest.php`, `tests/Unit/Enums/AdminNavigationGroupTest.php`):

- [x] Owner sees the dashboard page with shop name as brand
- [x] Panel navigation contains a "New Sale" link to `sales.create`

### Phase 2.6: Staff Account Management (Filament `UserResource`) ✅

**Stories:** US-1.3

- `App\Filament\Resources\Users\UserResource` in the Settings group: list (name, email, role, active, created; active filter), create staff (name, email, password + confirmation), edit name/email, row and header actions Reset password / Deactivate / Activate. No delete action and no view page (`canDelete*` return false).
- Role is always `staff` on create (`App\Actions\Users\CreateStaffUser`, `findOrCreate` on the role). Forms have no role or `is_active` field.
- `UserPolicy` abilities `resetPassword`, `deactivate`, `activate`: Owner acting on someone else. Filament `->authorize()` hides them on the Owner's own row, and the action classes (`ResetStaffPassword`, `ChangeUserActivation`) re-check the policy, so forged Livewire calls are refused. Owners can manage other Owners (accepted risk, Phase 2.6 security review).
- Password reset rotates `remember_token` and deletes the target's rows in `sessions`. ⚠️ This only works with `SESSION_DRIVER=database`; switching drivers requires `AuthenticateSession` in the `web` group.
- Activity log: `User` uses `LogsActivity` (log name `users`; only `name`, `email`, `is_active`; dirty only, no empty entries) plus a manual `password_reset` event without properties

**Tests** (`tests/Feature/Admin/UserResourceTest.php`):

- [x] Owner can create a staff user; the created user has only the `staff` role
- [x] Validation: name/email/password required, email unique
- [x] Owner can edit staff name and email
- [x] Owner can reset the staff password; the staff member can log in with the new password
- [x] Owner can deactivate and reactivate staff; the deactivated user cannot log in
- [x] Deactivate action is not available for the Owner's own record
- [x] Staff cannot access the resource (403)

### Phase 2.7: Profile Management ✅

**Stories:** US-1.5. Profile edit and password change exist (`/settings/profile`, `/settings/security`).

- Self-service account deletion removed: `profile.destroy` route, `ProfileController::destroy`, `ProfileDeleteRequest` and `delete-user.tsx`. `DELETE /settings/profile` now returns 405 (GET/PATCH share the URI). Accounts are managed by the Owner (2.6, no delete). Closes 2.4 security Medium #1.
- Role-agnostic sidebar cleanup in `app-sidebar.tsx`: nav = New Sale (`sales.create`) + Settings (`profile.edit`); starter-kit Repository/Documentation links removed; logo links to `dashboard` (role redirect, Owner → `/admin`). Role flag, "Admin panel" link and Products link stay in 2.9 / 5.2.
- Wayfinder output must be regenerated with `--with-form` (without it the `.form` helpers disappear).
- ⚠️ Open (security Medium, 2.7 review): changing your own email does not require the current password; consider re-authentication + notifying the old address.

**Tests** (`tests/Feature/Settings/*`):

- [x] ✅ (existing) Profile page renders; name/email update; email unique; password change requires current password
- [x] `DELETE /settings/profile` returns 405 and the user is kept and still authenticated (Owner and Staff). Replaced the two "delete account" tests, with approval.
- [x] Staff can update own profile (and the self-edit is in the activity log)

### Phase 2.8: Shop Settings Page ✅

**Stories:** US-7.1, US-5.1 (global threshold)

- Filament settings page `App\Filament\Pages\ManageShop` (spatie settings plugin, `/admin/manage-shop`, Settings group): shop name (required, max 255), currency (select from `App\Enums\Currency`: USD, EUR, GBP, UAH, PLN, CAD, AUD, CHF, JPY; ISO code only, no price conversion), timezone (searchable select, `timezone` rule), global low-stock threshold (int 0–65535, 0 disables low warnings). `canAccess()` and `canEdit()` require an active Owner.
- `AdminPanelProvider::boot()` sets the display timezone from settings (lazy `FilamentTimezone::set` closure, falls back to `config('app.timezone')` if settings are missing or invalid); storage and `app.timezone` stay UTC
- Audit: each save that changes something writes one activity entry (log name `settings`, causer = Owner, old/new values of the changed keys only) via `App\Actions\Settings\RecordShopSettingsChange`, inside the save transaction
- Rule for 6.1/7.1: shop-local periods (e.g. "today") are converted to UTC bounds using `ShopSettings::timezone` (DST-aware start/end of day). The helper is deferred to the first consumer. 2.9 should share the shop timezone (or format dates on the server) for Inertia pages.

**Tests** (`tests/Feature/Admin/ShopSettingsTest.php`, `tests/Feature/Access/RoleAccessTest.php`):

- [x] Owner can update all settings, and the values persist
- [x] Validation: threshold is an integer ≥ 0; timezone is a valid identifier; currency is a supported code
- [x] Staff cannot access the page (403); `/admin/manage-shop` appended to `ownerOnlyRoutes`

### Phase 2.9: Shared Inertia Props & Counter Layout ✅

- `HandleInertiaRequests` shares an explicit allow-list, never a whole `User` model: `auth.user` = `{id, name, email, is_owner}` (`null` for guests)
- `shop` = `{name, currency, timezone}` on every request, read via `App\Support\ShopContext` (falls back to `config('app.name')`, `USD`, `config('app.timezone')`); `AdminPanelProvider` uses the same class
- `lowStockCount` = low-stock plus out-of-stock products (archived excluded, via the `Product::lowStock()` / `outOfStock()` scopes); Owner only, `null` for Staff and guests and when settings are missing
- `adminUrl` = Filament admin panel URL; Owner only, `null` otherwise
- Sidebar by role: New Sale and Settings for everyone; Owner also gets an "Admin panel" link with the low-stock badge. The Products item is deferred to 5.2
- Mobile-first: bottom-fixed "New Sale" button below `md` (safe-area padded, hidden on `/sales/new`); `viewport-fit=cover` in the viewport meta
- Never share `purchase_price` or profit with Staff: explicit field lists, not whole models

**Tests** (`tests/Feature/Inertia/SharedPropsTest.php`, `tests/Feature/Support/ShopContextTest.php`):

- [x] Shared props contain the user's role flag and shop currency
- [x] Shared props never contain purchase prices or profit for Staff

---

## Phase 3: Categories & Products (Owner, Filament)

### Phase 3.1: Category Management ✅

**Stories:** US-2.1

- `CategoryResource`: list (name, products count), create/edit (name unique), delete with a guard. Deleting a category with products shows a notification and does not delete.
- Nesting: tree display/parent select (max 3 levels, parent select excludes self and descendants); products count includes descendants; delete refused when the category has children or products; route parent changes through one locked write path and validate parent_id as nullable|integer|exists; map CategoryHierarchyException and DB constraint errors to validation errors/notifications.
- Implemented: `CategoryResource` (Inventory group, Owner-only via `CategoryPolicy`, no view page, no bulk actions, no activity log). Table: name, parent, level, active products count (descendants included, archived excluded; two queries, rolled up in PHP).
- `App\Actions\Categories\SaveCategory` is the single locked write path (table lock inside a transaction; hierarchy and unique violations become `data.parent_id` / `data.name` validation errors). `DeleteCategory` refuses when the category has children or any product (archived too) and returns the reason, shown as a danger notification.
- Form: trimmed name with case-insensitive uniqueness rule; parent select shows path labels, excludes self, descendants and too-deep candidates, and is re-validated server-side (`nullable|integer|exists`).
- Residual risk: SQLite ignores `lockForUpdate` (dev/test only); `config/database.php` `transaction_mode` left unchanged.

**Tests** (`tests/Feature/Admin/CategoryResourceTest.php`):

- [x] Owner can list categories with product counts
- [x] Owner can create and rename a category; duplicate name fails validation
- [x] Owner can delete an empty category
- [x] Deleting a category with products is blocked and the category remains
- [x] Staff gets 403

### Phase 3.2: Create & Edit Product ✅

> Implemented backend: `SaveProduct` action, `ProductResource` (index/create/edit, no view/delete), `Product` activity log, `Category::pathOptions()`. Name uniqueness is case-insensitive and trimmed per category (MySQL collation may additionally treat accents as equal; accepted). Initial quantity capped at 2,147,483,647.
> Carry-overs: 3.3 (restoring a product can duplicate an active name; archived edit URL returns 404); 3.5 (names can be ambiguous across categories; quantity overflow guard); 4.2/4.3 (Receive/Adjust entry points and the US-2.3 link are still open; 4.3 must handle a zero delta, which `ChangeStock` rejects); 5.1 (archived check stays in `RecordSale`).

**Stories:** US-2.2, US-2.3

- `ProductResource` form: name, category (select + create option), SKU (optional), purchase price, selling price, low-stock threshold override. **Initial quantity on create only.**
- Warning helper text when selling price < purchase price (does not block)
- Name unique per category (ignoring archived products)
- On create, if quantity > 0, `ChangeStock` writes an `initial` movement (done in `CreateProduct::afterCreate` / an action class)
- Quantity is read-only on edit, with links to "Receive stock" and "Adjust stock"
- Activity log on Product (`name`, `category_id`, `purchase_price`, `selling_price`, `low_stock_threshold`, `sku`); only dirty attributes are logged
- Never write `quantity` from the form or inline edits; only `ChangeStock` changes it

**Tests** (`tests/Feature/Admin/ProductResourceTest.php`):

- [x] Owner can create a product with all fields; an `initial` stock movement equal to the quantity is written
- [x] Creating a product with quantity 0 writes no movement
- [x] Validation: required fields, prices ≥ 0, quantity integer ≥ 0, name unique within category, same name allowed in another category
- [x] Owner can edit name/category/prices/threshold; quantity is unchanged by an edit
- [x] Editing the selling price does not change `unit_price` on existing sale items
- [x] A price change is recorded in the activity log with old and new values
- [x] Staff cannot create or edit (403)

### Phase 3.3: Archive, Delete & Restore Product ✅

> Implemented backend: `RemoveProduct` (single delete-or-archive rule, decided under a row lock; an FK failure on an active product re-runs as archive, on an already archived one it refuses and leaves it archived), `RestoreProduct` (locks the product first, then its category, the same order as `SaveProduct`; refuses a case-insensitive name clash in the category), `ArchiveProducts` (bulk, archive only, one audit row per product), `ProductRemovalOutcome` enum, Filament wrappers, `TrashedFilter` labelled "Archived", Owner-only `*Any` policy methods. `SaveProduct` now refuses archived products and takes the category lock with an explicit locking read. Archive audit rows carry `properties.outcome=archived`; permanent deletes write a manual `permanently_deleted` row (old fields and quantity) inside the delete transaction.
> **Ledger exception:** the append-only ledger allows deleting only the `initial` movements of a product being permanently deleted (only via `forceDelete` of a product with no sale items and no other movement types).
> Archived hidden from New Sale, staff lookup and sale history are data-level only (archived rows are soft-deleted and sale items keep their name snapshot); the screens themselves are carried to 5.2, 5.3, 6.1 and 6.4.
> Carry-over 3.5: imported products have an `import` movement, so they can only ever be archived, never permanently deleted.

**Stories:** US-2.4

- Delete action: a product with **no** sale items and no movements other than `initial` is force-deleted (with its movements); otherwise it is soft-deleted (archived)
- `TrashedFilter` labelled "Archived"; restore action; bulk archive
- Archived products are hidden from the New Sale screen and staff lookup

**Tests** (`tests/Feature/Admin/ProductArchiveTest.php`):

- [x] A product without history is permanently deleted
- [x] A product with sales is archived (soft-deleted), not deleted
- [x] An archived product can be restored
- [x] Bulk archive archives the selected products
- [x] The sale history of an archived product still shows its name

### Phase 3.4: Product List — Search, Filter, Sort & Low-Stock Badges ✅

> Implemented backend: single low-stock definition `App\Support\LowStockAlert` (shared by the Inertia `lowStockCount` prop and the navigation badge; null when settings are unavailable, badge hidden at 0 or null). One "Stock" filter with two checkboxes (Low stock, Out of stock; union when both, active products only; low falls back to per-product overrides when settings are missing). Category filter with descendants (malformed or deleted ids ignored). Filters persist in session. Archived filter reworded ("Active products", "With archived products", "Only archived products") and the bulk-archive hide rule handles `'0'`, `0` and `false`. Quantity badge: danger at 0, warning when low, neutral for none, gray for archived. Remove, Restore and bulk archive dispatch `refresh-sidebar` on success. Name search is partial; non-ASCII case-insensitivity depends on the MySQL collation.
>
> **Manual checks left:** 360 px layout; non-ASCII name search on MySQL.

**Stories:** US-2.5, US-5.2 (list part)

- Columns: name (searchable), category (filter), purchase price, selling price, quantity (badge: danger at 0, warning when low, sortable)
- Filters: category, "Low stock", "Out of stock", archived. `->persistFiltersInSession()` + query-string search
- Hide purchase price on small screens (`->visibleFrom('md')`)
- Navigation badge: count of low-stock + out-of-stock products
- Nesting: category filter includes descendants using `selfAndDescendantIds()`.

**Tests** (`tests/Feature/Admin/ProductListTest.php`):

- [x] Search by partial, case-insensitive name returns matches only
- [x] Category filter returns only that category
- [x] "Low stock" filter respects the per-product override and the global threshold
- [x] "Out of stock" filter returns quantity = 0 only
- [x] Sorting by quantity and by selling price works
- [x] Navigation badge equals the number of low + out-of-stock products

### Phase 3.5: Import Products from Excel/CSV ✅

> Implemented backend: `ImportProducts` (Gate `import`, 2,000-row cap, one transaction per row, writes only through `SaveCategory` / `SaveProduct` / `ChangeStock`), `ReadImportSheet` (positional first-sheet reader, BOM stripped), `ProductImportField` enum (template headers, header guessing), `StoreFailedImportRows` (private `local` disk, formula neutralisation, 30-min expiry, cleaned on the next import), `DownloadFailedProductImportController` (route `admin.products.import-failures`: `auth` + `signed` + Owner gate). Filament header actions `ImportProductsAction` (upload, then column mapping in the same modal; file validated for type, size, readability and row cap before mapping) and `DownloadProductTemplateAction`. `ProductPolicy::import` (Owner only). `SaveProduct` and the product form now reject names that are blank after `mb_trim` (incl. U+00A0).
> Rules (user decisions, 2026-11-08): the file quantity is the absolute target (difference → `import` movement; blank = unchanged on a match, required for new); a new product's stock is an `import` movement (archive-only). Matching: SKU (archived SKU fails the row); else name among active products: a SKU-less name match takes the row's SKU, a different SKU is a conflict; several name matches → the one in the row's category, else ambiguous. A single name match in another category is updated and moved. Unmapped optional columns keep stored values; mapped blank clears them. In-file duplicates (SKU or category+name) fail as "Duplicate of row N". The failed-rows CSV contains only mapped columns.

**Stories:** US-2.7

- Header action "Import": upload `.xlsx` / `.csv` (max 2 MB), then a column-mapping step (selects pre-filled by header name)
- `App\Actions\Products\ImportProducts` reads the file with `SimpleExcelReader` and handles each row:
    - Validate the row
    - Match by SKU, else by name (case-insensitive, non-archived)
    - Update or create the product
    - Create missing categories
    - Quantity differences go through `ChangeStock` with type `import`
- Invalid rows are collected and do not stop the import. The summary notification shows created/updated/failed counts.
- Failed rows are downloadable as CSV (row number + errors) via a signed, temporary route
- Header action "Download template" (CSV with the expected headers)
- Nesting: import creates missing categories as root categories, matched case-insensitively by name.

**Tests** (`tests/Feature/Admin/ProductImportTest.php`, using fixture files in `tests/Fixtures/`):

- [x] CSV import creates new products and categories
- [x] XLSX import creates new products
- [x] A row matching an existing SKU updates that product
- [x] A row without SKU matching an existing name (different case) updates that product
- [x] A changed quantity writes an `import` stock movement with the correct delta
- [x] Invalid rows (missing name, non-numeric price, negative quantity) are skipped; the other rows are imported
- [x] The summary counts match (created/updated/failed)
- [x] The failed-rows download contains the failed rows and error messages
- [x] A non-spreadsheet file upload is rejected
- [x] The template download returns the expected header row
- [x] Staff cannot import (403)

---

## Phase 4: Stock Management (Owner, Filament)

### Phase 4.1: `ChangeStock` Action (core) ✅

> Implemented: `App\Actions\Stock\ChangeStock` is the only writer of `quantity`; rejects a zero change, rejects results above 4,294,967,295, allows archived products, syncs the passed model. `InsufficientStockException` carries product, requested change and available quantity.

- `App\Actions\Stock\ChangeStock::handle(Product, int $change, StockMovementType, ?User, ?Model $reference, ?StockAdjustmentReason, ?string $note): StockMovement`
- Runs in a transaction with `lockForUpdate()` on the product. Throws `InsufficientStockException` if the result would be < 0. Updates `quantity` and writes the movement with `quantity_after`.

**Tests** (`tests/Feature/Stock/ChangeStockTest.php`):

- [x] Positive and negative changes update the quantity and write a movement with the correct `quantity_after`
- [x] A change leading to negative stock throws and changes nothing
- [x] The reference morph is stored and resolvable

### Phase 4.2: Receive Stock ✅

> Implemented backend: `App\Actions\Stock\ReceiveStock` (Gate `create` on `StockReceipt`, validation of all lines, idempotency via a unique `stock_receipts.idempotency_key`, one transaction, product rows locked in ascending id order, stock written only through `ChangeStock` `stock_in`, price changed only when it differs so the activity log records old/new). Filament page `ReceiveStock` (`/admin/receive-stock`, Owner only, `#[Locked]` idempotency key, `?product=` pre-selection) and the row action `ReceiveStockAction` on `ProductResource`. The US-2.3 "Receive stock" link on the product edit page is done.
> User decisions (2026-11-10): run 4.2 instead of the requested 4.1 (4.1 `ChangeStock` was already done); no commit, branch or PR (no remote), PR draft file only.
> Carry-overs: the low-stock widget entry point goes to 7.4 (the widget does not exist yet); `StockReceiptPolicy` still lets the Owner update/delete receipts (Medium, follow-up); MySQL lock order and the race fallback are untested (SQLite only); 7 PHPStan errors remain in phase 3.5 files (`ImportProducts`, `StoreFailedImportRows`).

**Stories:** US-3.1

- Filament page `ReceiveStock` with a repeater of lines: product (searchable select), quantity (int ≥ 1), optional new purchase price. Plus an optional note and `received_at` (default now).
- Save creates a `StockReceipt`, calls `ChangeStock` (`stock_in`) per line and updates `purchase_price` when given
- Also available as a row action on `ProductResource` (single product) and from the low-stock widget

**Tests** (`tests/Feature/Admin/ReceiveStockTest.php`):

- [x] Receiving several lines increases each product's quantity
- [x] A `StockReceipt` is created with the note and user; each line writes a `stock_in` movement referencing it
- [x] An optional purchase price updates the product's purchase price; past sale items are unchanged
- [x] Validation: at least one line; quantity is a positive integer; product required
- [x] Staff gets 403

### Phase 4.3: Manual Stock Adjustment ✅

> Implemented backend: `App\Actions\Stock\AdjustStock` (Gate `create` on `StockMovement`; locks the product row and refuses archived or deleted products under the lock; calculates the change from the locked quantity, so the counted value wins; turns a zero change and out-of-range values into validation errors; writes stock only through `ChangeStock` as `adjustment`, with the reason and a trimmed note). Enum `StockAdjustmentMode` (`change_by`, `set_count`). Filament row action `AdjustStockAction` on `ProductResource`, also a hint action next to "Receive stock" on the product edit page (closes the US-2.3 carry-over); the displayed quantity refreshes after a save.
> User decisions (2026-11-12): reject a zero change; refuse archived products; the counted value wins; accept the double-submit risk (no idempotency key, no migration); the other questions use the recommended defaults (all reasons in both modes; the count is capped at 2,147,483,647); no commit, branch or PR (no remote), PR draft file only.
> Carry-overs: 6 Low/Info security recommendations (no idempotency key; the policy ignores `is_active`; add a `string` rule to the note; the broad `InvalidArgumentException` catch; control and bidi characters in the note; no Livewire-level forged-call tests); MySQL locking untested (SQLite only); 7 PHPStan errors remain in phase 3.5 files (`ImportProducts`, `StoreFailedImportRows`); 4.4 should show the reason, the note and the derived "before" quantity.

**Stories:** US-3.2

- `ProductResource` row action "Adjust stock". Mode is either "change by (+/-)" or "set counted quantity". Reason (enum select) is required; note is required when the reason is `Other`.

**Tests** (`tests/Feature/Admin/StockAdjustmentTest.php`):

- [x] "Change by −3" decreases the quantity and logs an `adjustment` with reason and note
- [x] "Set counted quantity 7" results in quantity 7 with the correct delta logged
- [x] An adjustment resulting in negative stock fails validation
- [x] The reason is required; the note is required for `Other`

### Phase 4.4: Stock Movement History ✅

> Implemented: `StockMovementResource` (`/admin/stock-movements`, Inventory group, index page only, `canCreate()` false, not globally searchable) and a read-only `StockMovementsRelationManager` on `ProductResource`, sharing `StockMovementsTable::configure(Table, bool $forProduct)`. Columns: date (shop timezone), product (archived marker), type badge, signed coloured change, derived "before", after, user (placeholder when null), reason, note, reference label. Sorted `created_at` desc, then `id` desc. Filters: product (searchable, includes archived; label shows SKU and category), type (multiple), date range (shop-timezone days converted to UTC, inclusive, either bound alone, reversed range swapped); persisted in session. `AdjustStockAction` dispatches `stock-movements-changed` so the history refreshes on the edit page. `StockMovementPolicy` unchanged.
> User decisions (2026-11-17): archived-product history only through the global product filter; reference is a plain-text label ("Sale #12", "Refund on sale #12", "Receipt #5") until 6.2; stock_in rows fall back to `StockReceipt.note`; refresh the history after Adjust stock; keep filacheck's rewrite of the deprecated assertions in `StockAdjustmentTest.php`; no commit, branch or PR (no remote), PR draft file only.
> Carry-overs: 6.2 must turn the reference labels into links (`TODO(6.2)` in `StockMovementsTable`); 5 Low/Info security items (a forged non-date filter value causes a 500 that persists in the session filter, so accept only `Y-m-d`; `%`/`_` act as wildcards in the product filter search; a forged non-string search term causes a TypeError; control/bidi characters in notes, from 4.3; the policy ignores `is_active`, from 4.3); 7 PHPStan errors remain in phase 3.5 files (`ImportProducts`, `StoreFailedImportRows`).

**Stories:** US-3.3

- `StockMovementResource` (list only, no create/edit/delete) + `StockMovementsRelationManager` on the product
- Columns: date, product, type badge, change (+/- coloured), quantity after, user, reason/note, reference link (sale → Sale view)
- Filters: product, type, date range

**Tests** (`tests/Feature/Admin/StockMovementResourceTest.php`):

- [x] The list shows movements newest first
- [x] Filtering by product, type and date range works
- [x] There are no create, edit or delete routes or actions
- [x] The product relation manager shows only that product's movements

---

## Phase 5: Sales Recording (Owner + Staff, Inertia React)

### Phase 5.1: `RecordSale` Action ✅

> Implemented backend: `App\Actions\Sales\RecordSale` (Gate `create` on `Sale` first; UUID key check; input validation before any write: non-empty lines, quantity 1..2,147,483,647, duplicate product ids rejected "already on line N"; key lookup before any stock/archive check, so a replay returns the existing sale even after it used the last unit). One transaction: the `Sale` row is inserted first with placeholder totals to claim the unique key (a concurrent twin gets `UniqueConstraintViolationException` and receives the committed sale); products locked `withTrashed` in ascending id order; archived/missing → `ValidationException` on `lines.{i}.product_id`; stock checked for all lines before writing, the first short product (id order) throws `InsufficientStockException`; snapshots and totals in integer cents via `Money` with an overflow guard (`lines.{i}.quantity` / `lines`); `ChangeStock` (`sale`, reference = sale) per line. `number` comes from the existing `Sale::booted` hook. No migrations, no UI.
> User decisions (2026-11-17): reject duplicate lines; report the first short line; validation error on money overflow; same key from another user returns the existing sale; no line cap; no activity log on creation. Work on branch `phase-5-1-record-sale-action` (not merged to main).
> Carry-overs for 5.3/5.4 (security Medium): authorize `view` on the returned sale before exposing any of it (a replayed key can belong to another user); send Staff explicit field lists, never the `Sale`/`SaleItem` models or the exception's `product` (cost and `purchase_price` are not hidden); issue a fresh server-side idempotency key after every successful sale (a replay with different lines silently returns the original sale). Low: `StoreSaleRequest` should cap lines and validate `integer|min:1|max:2147483647` and `distinct` product ids; `SalePolicy::create` ignores `is_active`. The concurrent same-key branch and MySQL locking are untested (SQLite only). 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-4.2, US-4.3

- `App\Actions\Sales\RecordSale::handle(User, array $lines, string $idempotencyKey): Sale`
    - Runs in a transaction; locks the products in a stable (id) order
    - Validates that stock is sufficient for all lines, and the whole sale fails if any line is short
    - Snapshots `unit_price` / `unit_cost` / `product_name`, computes totals in cents and generates `number`
    - Calls `ChangeStock` (`sale`) per line
- The same `idempotency_key` returns the existing sale instead of creating a new one

**Tests** (`tests/Feature/Sales/RecordSaleTest.php`):

- [x] Creates the sale, items and totals correctly (`total_amount`, `total_cost`)
- [x] Decreases stock for each product and writes a `sale` movement referencing the sale
- [x] Price snapshots stay unchanged after a later product price edit
- [x] If one line exceeds stock, nothing is saved and all quantities are unchanged
- [x] Calling twice with the same idempotency key creates exactly one sale
- [x] Archived products cannot be sold

### Phase 5.2: Product Lookup Page (Staff + Owner) ✅

> Implemented: `GET /products` (`products.index`, `auth` group) → `ProductLookupController@index` → Inertia `products/index`. `ProductLookupRequest` authorizes `viewAny` on `Product` (role-less users get 403) and sanitises input without redirects: `search` only if a string, trimmed, max 100 chars, matched as `lower(name) like ? escape '!'` with `!`, `%`, `_` escaped; `category` only if a positive integer of an existing category (descendants via `selfAndDescendantIds()`), otherwise ignored. 25 per page, name then id, `withQueryString()`. `ProductLookupResource` (explicit fields, reusable by 5.3): `id, name, category` (leaf name), `selling_price` (string), `quantity`, `stock_status` (`ok|low|out`). The global threshold is read once per request; when settings are missing, `low` comes from the per-product override only. A parity test (72 cases) keeps `stock_status` in line with `Product::isLowStock()`/`isOutOfStock()` and the scopes. Props also carry `categories` (`[{id, name: "Root > Child"}]`) and the sanitised `filters`. React page `resources/js/pages/products/index.tsx` (debounced search with partial reloads, category select, cards at 360 px, prev/next paging, text stock badges) and `resources/js/lib/format-money.ts` (`Intl.NumberFormat` with `shop.currency`). Products sidebar item for everyone in `app-sidebar.tsx`.
> User decisions (2026-11-17): role-less users get 403 (the sidebar link stays visible); leaf category name on items, full paths only in the filter; 25 per page, fixed name sort, no sort UI and no low/out filters; missing settings → per-product override only. Work on branch `phase-5-2-product-lookup-page` (not merged to main).
> Carry-overs: 360 px layout and sidebar highlight not checked in a browser; MySQL collation and `ESCAPE '!'` untested (SQLite only). Security Low: configure `trustHosts()`/trusted proxies (absolute pagination URLs come from the Host header; app-wide); `appends()` only `search`/`category` instead of `withQueryString()`; log the swallowed `QueryException` in the threshold lookup; optionally hide the Products link for role-less users; the "Placeholder: Phase 5.3" comment in `routes/web.php` now sits above the products route. The default `node` is v18, which breaks `vp check`/`vp build`; use Node 24 (`nvm use 24`). 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-2.6, US-5.2 (staff indicators)

- `ProductLookupController@index` → Inertia `products/index`. Paginated, with `search` and `category` query params.
- Props per product: id, name, category, selling_price, quantity, stock_status (`ok|low|out`). **No `purchase_price`**, even for the Owner on this page.
- Uses an API-resource-style transformer `ProductLookupResource`
- Use an explicit-field resource (no `parent::toArray()`); test that `purchase_price` is missing
- Nesting: category filter includes descendants using `selfAndDescendantIds()`.
- Carry-over from 2.9: add the **Products** nav item to the sidebar (Staff and Owner). It was deferred because no route exists before this phase.

**Tests** (`tests/Feature/Sales/ProductLookupTest.php`):

- [x] Staff and Owner can view the page
- [x] Search and category filter narrow the results
- [x] Archived products are excluded
- [x] The props never include `purchase_price` (assert missing on every item)
- [x] `stock_status` is `low` / `out` according to the thresholds
- [x] Guest is redirected to login

### Phase 5.3: New Sale Screen ✅

> Implemented: `GET /sales/new` (`sales.create`) is now `SaleController@create` (`Gate::authorize('create', Sale::class)`) rendering `sales/create` with `idempotencyKey` (fresh `Str::uuid()` per load) and `categories` (`Category::treeForPicker()`: `[{id, name (leaf), parent_id}]` by name). New `GET /sales/products` (`sales.products`, invokable `SaleProductSearchController`, `SaleProductSearchRequest` authorizes `create Sale`) returns `{data: [...]}` via `ProductLookupResource`: in stock (`quantity > 0`), non-archived, max 25, name then id; an empty query returns the first 25. The 5.2 search logic is shared, not copied: `Product::matchingName` / `inCategoryTree` scopes, `Product::globalLowStockThresholdOrNull()` (now logs `QueryException`, closing the 5.2 Low), and the `SanitizesProductSearch` trait used by both requests. React: `pages/sales/create.tsx` with `hooks/use-product-search.ts` (300 ms debounce, `useHttp`, request-id guard against stale replies, 401 → login, 419 → reload), `lib/cart.ts` (reducer, integer cents), `components/sales/*` (category chips with drill-down, results, cart line with +/− and typed quantity clamped to stock, sticky total bar). "Complete sale" is rendered but always disabled.
> User decisions (2026-11-17): role-less users get 403 on both routes (approved edits to `SharedPropsTest` and `RegistrationDisabledTest`); "Complete sale" shown and disabled until 5.4; empty search returns the first 25 in-stock products; `SalesCreatePlaceholderTest.php` kept unchanged; categories as `{id, name, parent_id}`, "−" disabled at 1 with an explicit Remove, cart in memory only. Work on branch `phase-5-3-new-sale-screen` (not merged to main).
> Carry-overs for 5.4: refresh the idempotency key after every successful sale (history restore brings back a used key); authorize `view` on a replayed sale and ideally reject a key replayed by another user; optionally `encryptHistory` on the page and `clearHistory` on logout; enable "Complete sale" when the cart has at least one line and post `lines[{product_id, quantity}]` + `idempotency_key` from the cart state. Security Low: `toCents` in `cart.ts` returns 0 for a malformed price and drops the fraction of a price for 0-decimal currencies (JPY; display only); the threshold warning logs without a stack trace and on every search during an outage; `/sales/products` has no rate limit; invalid UTF-8 in search is not scrubbed; the 5.2 `withQueryString()` item is still open. Not checked: 360 px layout and cart behaviour in a browser (incl. a possible gap below the sticky bar from the layout's mobile bottom padding); MySQL collation and `ESCAPE '!'`. 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-4.1

- `GET /sales/new` (`sales.create`) → Inertia `sales/create`. Props: categories and a fresh `idempotencyKey` (uuid).
- `GET /sales/products?search=` returns JSON search results (in stock, non-archived; same fields as 5.2). Use the Inertia v3 `useHttp` hook on the client.
- React page: search box with instant results and a category chip filter; the cart shows lines with +/- buttons and a qty input capped at stock; adding the same product again increments it; remove line; sticky total + "Complete sale" button; large touch targets and no horizontal scroll at 360 px
- Unit price is not editable
- Nesting: category chips must stay usable at 360 px with nested categories (e.g. show roots, drill down).

**Tests** (`tests/Feature/Sales/NewSalePageTest.php`):

- [x] Owner and Staff can open the page; it includes an idempotency key
- [x] Product search returns only in-stock, non-archived products matching the term
- [x] Search results contain no `purchase_price`
- [x] Guest is redirected to login

### Phase 5.4: Complete Sale & Confirmation ✅

> Implemented: `POST /sales` (`sales.store`, `SaleController@store`) validates with `StoreSaleRequest` (`lines` list of 1–100, `lines.*.product_id` integer, `distinct`, exists and not trashed, `lines.*.quantity` integer 1…`RecordSale::MAX_LINE_QUANTITY`, `idempotency_key` uuid lowercased; only `product_id`, `quantity` and the key are read, client prices are ignored) and calls the new `CompleteSale` action, which wraps the unchanged `RecordSale`. `CompleteSale` turns `InsufficientStockException` into a `lines.{i}.quantity` error naming the product and the available quantity, and on a replay rejects the key (one generic `idempotency_key` message) when the stored sale belongs to another user or its items differ from the posted lines. A failed submit comes back with a fresh `idempotencyKey`. Success redirects to `GET /sales/{sale}/done` (`sales.show`, numeric `{sale}`), which runs `Gate::authorize('view')` before loading anything and renders `sales/show` from `SaleConfirmationResource` (explicit fields: `id, number, status, status_label, sold_at, item_count, total_amount, lines[{id, product_name, quantity, unit_price, line_total}]`, plus `profit` for the Owner only; the key is absent for Staff, refunds load for the Owner only). React: "Complete sale" enabled with at least one line and disabled while sending, posts the cart with the key read from props at submit time, keeps the cart on errors (`preserveState`), shows per-line errors, 401 → login, 419 → reload; new `pages/sales/show.tsx` with a non-prefetched "New sale" link. Security fix pass (both High): the sidebar "New Sale" item is no longer prefetched (`NavItem.prefetch`), `create()` calls `Inertia::encryptHistory()`, `store()` calls `Inertia::clearHistory()`, and `create.tsx` keeps a sessionStorage list of used keys (max 50) and reloads `only: ['idempotencyKey']` when the current key is used.
> User decisions (2026-11-19): the development phase covers backend and the React frontend; a key whose sale was recorded by another user is rejected for every role, Owner included; a used key with a different cart is rejected by comparing the posted lines with the stored items (no migration); 100-line cap; the Owner sees sale-level profit only (no per-line cost); Staff may reopen their own confirmation pages with no time limit. Work on branch `phase-5-4-complete-sale-confirmation` (not merged to main).
> Carry-overs: replaying a key for a product archived since the first submit now fails validation instead of returning the sale. Security Medium (deferred): Owner profit stays in plaintext Inertia history after logout on a shared device (enable app-wide `encryptHistory` and `clearHistory` on logout via a custom Fortify `LogoutResponse`); a same-user replay with a different cart gets a generic "start a new sale" message without naming the sale already recorded, which can invite a duplicate after a lost response. Security Low: no rate limit on `POST /sales`; `SalePolicy::create` still ignores `is_active` (covered by `EnsureUserIsActive`); tests lack a role-less user on `sales.show`, and the key scan covers only `props.sale`. History encryption needs HTTPS: on plain HTTP (the `.local` host) only the sessionStorage guard protects back/forward. Not checked: browser QA of back after a sale, sidebar re-click within 30 s, the 401/419 flows and the 360 px layout; MySQL row locking (SQLite only). `CompleteSale::stockErrorKey` fallback line is unreachable (96.6% line coverage). `npm run check` needs Node ≥ 20 (crashes on v18). 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-4.2

- `POST /sales` (`sales.store`) with `StoreSaleRequest`: `lines` array min 1, `lines.*.product_id` exists and not trashed, `lines.*.quantity` int ≥ 1, `idempotency_key` uuid. Calls `RecordSale`.
- `InsufficientStockException` becomes a validation error naming the product
- Redirects to `GET /sales/{sale}/done` (`sales.show`): sale number, lines, total, "New sale" button. Profit is shown only when the user is the Owner.
- Staff may view only sales they recorded, and only on this confirmation page

**Tests** (`tests/Feature/Sales/StoreSaleTest.php`):

- [x] Staff can record a sale and is redirected to the confirmation page; the sale is attributed to them
- [x] Validation: empty lines, a quantity of 0, an unknown product and an archived product are rejected
- [x] Quantity above stock returns a validation error, and no sale or stock change happens
- [x] A double submit with the same idempotency key creates one sale
- [ ] The Staff confirmation page props contain no profit or cost fields
- [ ] The Owner confirmation page includes profit
- [ ] Staff cannot view another user's sale confirmation (403)
- [ ] Price sent from the client is ignored (server uses the product selling price)

---

## Phase 6: Sales History & Corrections (Owner, Filament)

### Phase 6.1: Sales History ✅

> Implemented: read-only `SaleResource` list at `/admin/sales` (Owner panel only, Sales group, no create, edit, view or delete pages or actions). Columns: number, sold_at in shop timezone, recorded by, items (sum of quantities), total (gross), profit (refunds deducted), status badge. Filters: date preset (Today, Yesterday, This week, This month, Custom), status (all 4 cases, multiple) and recorded by (individual user, deactivated users included). Default sort is `sold_at` newest first. Summary row covers all filtered pages and excludes voided sales. `App\Support\ShopPeriod` computes half-open shop-timezone UTC bounds (week starts Monday, invalid custom dates ignored, reversed range swapped). `App\Enums\DateRangePreset` holds the preset keys. No migration, no React change.
>
> User decisions (2026-11-19): the summary deducts each listed sale's own refunds, whatever the refund date (matches row profit); the Total column stays gross; the user filter picks an individual user; Items is the sum of quantities (matches 5.4 `item_count`); "This week" starts on Monday, set explicitly; the list opens with no date filter; all 4 `SaleStatus` cases are offered in the status filter; Filament only (no `resources/js` changes). Work on branch `phase-6-1-sales-history` (not merged to main).
>
> Carry-overs: Security Low: a crafted `?filters[status][values][0][]=x` link can 500 `/admin/sales` and stick in the session (panel-wide pattern, also on StockMovements and Products; hardening optional); no `Cache-Control: no-store` on admin pages, so Back after logout may show profit from bfcache (panel-wide, Info); `toCents()` maps non-numeric aggregates to `0` (Low, consider throwing); `tableRecordsPerPage` not validated (Info). Forward guard for 6.3/6.4: `SalePolicy::update`, `delete`, `restore` and `forceDelete` still return true for the Owner; before adding any record action, return false there and use dedicated abilities (`void`, `refund`) on custom actions, plus a `Gate::forUser($owner)->denies('delete', $sale)` test. StockMovementsTable sorts by id before the sort column (id-first, only valid while ids follow time). 6.1 summary deducts refunds per listed sale, while 7.1 deducts by refund date; document the difference. Not done: SQLite only (MySQL untested); browser QA at 360 px. 7 PHPStan errors remain in phase 3.5 files (ImportProducts, StoreFailedImportRows).

**Stories:** US-6.3

- `SaleResource` list: number, sold_at (shop timezone), recorded by, items count, total, profit, status badge
- Filters: date range with presets (Today, Yesterday, This week, This month, Custom), status, user. Default sort is newest first.
- Summary row: revenue, profit and count for the filtered, non-voided sales (refunds deducted)

**Tests** (`tests/Feature/Admin/SaleResourceListTest.php`):

- [x] Lists sales newest first
- [x] The date filter "Today" uses the shop timezone (a sale at 23:30 local time is on the correct day)
- [x] Status and user filters work
- [x] Summary totals exclude voided sales and deduct refunds
- [x] Staff gets 403

### Phase 6.2: Sale Details ✅

> Implemented: read-only `ViewSale` page at `/admin/sales/{record}` on the 6.1 `SaleResource` (Owner panel only; pages are `index` and `view`, no create or edit routes; `getHeaderActions()` returns `[]`). The infolist (`Sales/Schemas/SaleInfolist.php`, the repo's first) has sections Sale (number, sold_at in shop timezone, recorded by, status), Items (product name snapshot with an "(archived)" marker, quantity, unit price, unit cost, line total, gross line profit, refunded quantity), Totals (total, profit = `Sale::profit`, plus refunded amount and refunded cost when refunds exist), Void (reason, voided by with a placeholder when the user is gone, voided at; voided sales only) and Refunds (oldest first: date, user, reason, amount and a nested items table; only when present). Details are eager-loaded in `ViewSale::resolveRecord`, so the query count stays flat as lines and refunds grow. New integer-cent accessors `SaleItem::line_profit`, `Sale::refunded_amount` and `Sale::refunded_cost`; `Sale::profit` is unchanged, so the page and the 6.1 list show the same figure. `SalePolicy::update`, `delete`, `restore` and `forceDelete` now return false for everyone (closes the 6.1 guard). Sales history rows open the page through `recordUrl` (still no record actions). Stock-movement Sale, Void and Refund references link to the sale view (refunds via `sale_id`); receipts and "(deleted)" references have no link; label text unchanged. `peck.json` ignores "infolist".
>
> User decisions (2026-11-20): line profit is gross (`line_total − line_cost`) with a refunded-quantity column; sale profit is net of refunds (equals `Sale::profit`), with refunded amount and refunded cost shown in the totals; refunds are listed oldest first; `SalePolicy` update/delete/restore/forceDelete deny now, `void`/`refund` abilities are left to 6.3/6.4; approved edits to `SaleResourceListTest` (the view route now exists), `PolicyTest` (the "only owners may restore or force delete sales" test became "nobody may update, delete, restore or force delete sales") and `StockMovementResourceTest`; the whole list row opens the view (no View action); references keep the "Sale #id" text; archived lines get an "(archived)" marker; Filament only, no `resources/js` changes; no Void/Refund actions. Work on branch `phase-6-2-sale-details` (not merged to main).
>
> Carry-overs: US-6.4 AC5 (Void and Refund actions) stays open for 6.3/6.4. Guard for 6.3/6.4: add dedicated `void`/`refund` policy abilities instead of re-enabling `update`/`delete`; actions must use `->authorize(...)` and `requiresConfirmation()`, and set `voided_by`/`user_id` from the logged-in user. A voided sale still shows a profit figure (total minus cost), as in the 6.1 list. Security Low: admin pages are not served `Cache-Control: no-store`, so the back button after logout can redisplay them, and this page now shows unit cost and profit per line (panel-wide, pre-existing); control/bidi characters in reasons and names are escaped but can spoof text; no `trustHosts()`/`trustProxies()`. Info: `SaleInfolist` uses `$record->product->trashed()` without `?->` (safe today because the foreign key blocks hard-deleting a product with sales); the escaping test covers `void_reason` only, not the refund reason or the product name snapshot. Not checked: the 7-column items table at 360 px in a browser; MySQL (SQLite only). 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-6.4

- `ViewSale` infolist: header data; items with qty, unit price, unit cost, line total, line profit; totals; void info; refunds list (date, user, reason, items, amount)

**Tests** (`tests/Feature/Admin/SaleViewTest.php`):

- [x] Shows all lines with snapshotted prices and correct line profit
- [x] Shows the void and refund history when present

### Phase 6.3: Void Sale ✅

> Implemented: `App\Actions\Sales\VoidSale::handle(User $actor, Sale $sale, string $reason)` checks the new Owner-only `SalePolicy::void` ability, trims the reason (required, max 255, `ValidationException` keyed `reason`), then in one transaction locks the sale row, re-checks `status = completed` (otherwise `App\Exceptions\SaleNotVoidableException`), locks products in ascending id order (as `RecordSale`), writes one `ChangeStock` `void` movement per line for `refundableQuantity()` (lines with nothing to restore are skipped; the actor is the movement user and the sale the reference), sets status `voided`, `voided_at`, `voided_by` (from the actor) and `void_reason`, and writes a manual activity entry (log `sales`, event `voided`, causer = actor, properties `{old, attributes}`). A `ChangeStock` overflow becomes `SaleNotVoidableException` and rolls the whole void back. Filament `Sales/Actions/VoidSaleAction` ("Void sale") is the only `ViewSale` header action: `->authorize('void')`, `requiresConfirmation()`, danger colour, required text-only reason (max 255), visible for completed sales only; validation errors map onto the modal field, a refusal shows an escaped danger notification and reloads the record, success shows "Sale voided". `ViewSale::hydrate()` calls `parent::hydrate()` (so `SalePolicy::view` runs on every Livewire round-trip) and re-applies `SaleInfolist::loadDetails()` (closes the 6.2 security Info on missing eager loads after re-hydration). `SalePolicy::update`, `delete`, `restore` and `forceDelete` still return false. No migration and no `resources/js` changes.
>
> User decisions (2026-11-20): only `completed` sales are voidable; the "minus already refunded quantities" rule is kept as a defensive guard (a completed sale has nothing refunded), so partially refunded, refunded and voided sales hide the action and the action class throws. "Excluded from dashboard totals" is proven through `Sale::countable()` and the 6.1 summary row; "cannot be voided or refunded again" tests the void half only (see carry-overs). Activity is a manual entry, `LogsActivity` is not added to `Sale` (keeps the 5.1 decision). Approved rewrite of the 6.2 `SaleViewTest` "no header actions" test (the only header action is `void`, hidden unless the sale is completed) and a new `PolicyTest` case "only owners may void sales". After the security review (0 Critical/High) the Medium finding and three Lows (array reason, unescaped refusal notification body, dropped exception chain) were fixed in a fix pass. Work on branch `phase-6-3-void-sale`, created from `phase-6-2-sale-details` because main does not contain 6.2 yet (not merged to main).
>
> Carry-overs: dashboard exclusion of voided sales is proven via `Sale::countable()` only; 7.1/7.2 must build on `countable()`. The "cannot be refunded again" half goes to 6.4: `RefundSale` must lock the sale row first, refuse voided sales and use a dedicated `refund` ability. 8.1 activity viewer must read the void entry from `properties` (not `attribute_changes`) and escape `properties.attributes.void_reason`. If `VoidSale` ever gets a caller outside the Owner panel, re-check the `is_active` rule there. A Staff replay of a 5.4 idempotency key for a since-voided sale returns the voided sale with no stock change. No test asserts the escaped refusal notification body. Security Low (not fixed): a reason made only of zero-width/format characters (U+200B, U+FEFF, …) passes the trim and shows blank in the audit trail (same family as the deferred control/bidi characters). Info: a MySQL lock-wait timeout or deadlock surfaces as a 500 (fully rolled back; single transaction attempt). Not checked: concurrent voids and row locking on MySQL (SQLite ignores `lockForUpdate`; only the status re-check under the lock is tested); the void modal at 360 px in a browser. 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-4.4

- `App\Actions\Sales\VoidSale`: only for status `completed`, reason required. In a transaction it restores the stock of each item (minus already refunded quantities) via `ChangeStock` (`void`), sets status/voided_at/voided_by/void_reason and logs activity.
- Filament action with a confirmation modal; hidden unless the sale is voidable

**Tests** (`tests/Feature/Admin/VoidSaleTest.php`):

- [x] Voiding restores all quantities and writes `void` movements referencing the sale
- [x] Status becomes `voided` with reason, user and timestamp
- [x] A voided sale is excluded from dashboard totals (via `Sale::countable()` and the 6.1 summary; dashboard itself in 7.1/7.2)
- [x] A voided sale cannot be voided or refunded again (void half; refund half in 6.4)
- [x] The reason is required
- [x] A partially refunded sale cannot be voided (action hidden and action class throws)
- [x] Staff cannot void (403)

### Phase 6.4: Refund Items ✅

> Implemented: `App\Actions\Sales\RefundSale::handle(User $actor, Sale $sale, array $quantities /* sale_item_id => qty */, string $reason, bool $returnToStock = true): SaleRefund` checks the new Owner-only `SalePolicy::refund` ability, trims and validates the reason (required, max 255) and the quantities (whole numbers, at least one line above 0; errors keyed `reason`, `lines`, `lines.{sale_item_id}`), then in one transaction locks the sale row, re-checks `Sale::isRefundable()` (status `completed` or `partially_refunded`; otherwise `App\Exceptions\SaleNotRefundableException`), locks the sale's items, re-checks that every line belongs to the sale and that each quantity is ≤ `refundableQuantity()`, creates the `SaleRefund` and its items with amounts and costs in integer cents from the line snapshots (`user_id` = actor, `refunded_at` = now, `returned_to_stock` on every item), increments `refunded_quantity`, writes one `ChangeStock` `refund` movement per line referencing the `SaleRefund` when stock is returned (products locked in ascending id order, archived ones included), sets status `refunded` when nothing is left to refund and `partially_refunded` otherwise, and writes a manual activity entry (log `sales`, event `refunded`, causer = actor). A `ChangeStock` overflow becomes `SaleNotRefundableException` (cause kept as `previous`) and rolls the whole refund back. Filament `Sales/Actions/RefundSaleAction` ("Refund") sits next to Void on `ViewSale`: `->authorize('refund')`, `requiresConfirmation()`, a fixed table repeater with one prefilled row per line that still has units (product, sold and refundable quantity shown read-only, quantity input default 0, max the refundable quantity; hidden `sale_item_id` validated `bail|integer|distinct`; no add, delete or reorder), one "Return to stock" toggle (default on) and a required text-only reason; visible only for a refundable sale with units left. Validation errors map onto the modal fields (per row through the repeater keys); a refusal shows an escaped danger notification and reloads the details; success shows "Sale refunded". No migration and no `resources/js` changes.
>
> User decisions (2026-11-20): one "Return to stock" toggle per refund (a mixed return is recorded as two refunds; per-line can be added later without a migration); fixed prefilled repeater rows; the refund-date test proves the 7.1 rule through `refunded_at` and `ShopPeriod` (Europe/Kyiv shop timezone, a refund late on D1 UTC counts in the shop's Today, not Yesterday), while the 6.1 summary deducts refunds per listed sale by design; a manual activity entry like the void; approved rewrite of the `SaleViewTest` header-actions test (now `void` and `refund`) and a new `PolicyTest` case "only owners may refund sales"; voided and fully refunded sales refuse refunds (this completes the refund half of the 6.3 test). After the security review (0 Critical/High) two Lows were fixed in a fix pass: a forged array line id is now a form error instead of a 500, and the sale's items are locked inside the transaction. The duplicate-refund Medium was deferred. Work on branch `phase-6-4-refund-items` from main (not merged to main).
>
> Carry-overs: Security Medium (deferred): if the response to a refund submit is lost and the Owner submits again, a second refund is recorded (capped by the units sold, but refunds cannot be undone in the app); the fix needs a migration (`sale_refunds.idempotency_key`, unique per sale, created when the modal opens and checked under the sale lock). Low: reasons made only of zero-width/format characters pass the trim in both refund and void (as in 6.3). Info: a MySQL lock-wait timeout or deadlock surfaces as a 500 (fully rolled back). The refund-date rule is proven via `refunded_at`; the 7.1 dashboard must deduct refunds by `refunded_at`. 8.1 activity viewer must escape `reason` and `lines[].product_name` in the refund entry, and the audit row stays atomic only while activity-log buffering is off. `SalePolicy::refund` ignores `is_active` (fine while the panel is the only caller). 9.1 discounts must pro-rate refund amounts. After an overflow refusal the notification can show HTML entities (escaped, then sanitized; cosmetic). Two tests call the private `formErrors` mapping through reflection because the stale-tab path is unreachable through Livewire. Not checked: the refund modal layout in a browser (column alignment with the hidden field, 360 px); concurrent refunds and row locking on MySQL (SQLite only). 7 PHPStan errors remain in phase 3.5 files.

**Stories:** US-4.5

- `App\Actions\Sales\RefundSale`: takes `[sale_item_id => qty]`, `returnToStock` (default true) and a reason
    - Validates qty ≤ `refundableQuantity`
    - Creates `SaleRefund` + items with amounts from the snapshots
    - Increments `refunded_quantity`
    - Restores stock via `ChangeStock` (`refund`) when `returnToStock` is true
    - Sets status to `partially_refunded` / `refunded`
- Filament action with a repeater of the sale's lines

**Tests** (`tests/Feature/Admin/RefundSaleTest.php`):

- [x] A partial refund of one line sets status `partially_refunded` and the correct refund amount and cost
- [x] Refunding everything sets status `refunded`
- [x] Refunding more than the refundable quantity fails validation
- [x] "Return to stock" off does not change stock or write a movement
- [x] "Return to stock" on increases stock and writes a `refund` movement
- [x] The refund reduces revenue and profit on the **refund date**, not the sale date (via `refunded_at` and `ShopPeriod`; dashboard itself in 7.1)
- [x] Staff cannot refund (403)

---

## Phase 7: Dashboard & Alerts (Owner, Filament)

### Phase 7.1: `SalesReport` Query Service ✅

> Implemented: `App\Services\SalesReport` (the first class in `app/Services`, no authorization of its own): `summary(CarbonPeriod $period): array{revenue: string, profit: string, sales_count: int, items_sold: int}` and `topProducts(CarbonPeriod $period, int $limit): list<array{product_id: int, name: string, quantity: int, revenue: string, profit: string}>`. Period bounds are copied to `CarbonImmutable` and converted to UTC; the start is inclusive and the end always exclusive (`>= start AND < end`), whatever the `CarbonPeriod` options; a period without an end, a bound with microseconds, or a `$limit` below 1 throws `InvalidArgumentException`. Revenue and profit are non-voided sales (`Sale::countable()`, used as a `whereIn` subquery) by `sold_at` minus refunds (`amount`, `cost_amount`) by `refunded_at`, summed in integer cents (`ROUND(x*100)`) and returned as 2-decimal strings via `Money::fromCents` (`'0.00'` for an empty period; can be negative in a refund-only period). `summary()` runs 4 fixed aggregate queries inside one `DB::transaction()` (sales, items sold, refund headers, refunded units); `topProducts()` is one query: a `UNION ALL` of sold lines and negated refunded lines in the period (alias `report_lines`), joined to `products` (archived included, current name), grouped by `product_id`, `HAVING` net quantity > 0, ordered by quantity desc, revenue desc, `product_id` asc. A private `integer()` helper throws `UnexpectedValueException` on a non-numeric aggregate instead of returning 0. New `ShopPeriod::periodForPreset(DateRangePreset, ?CarbonInterface $now)` returns a `CarbonPeriodImmutable` with the existing shop-timezone UTC bounds. No migration (`sales.sold_at`, `sales.status` and `sale_refunds.refunded_at` are already indexed), no UI, no `resources/js` changes.
>
> User decisions (2026-11-20): keep the `CarbonPeriod` signature with an always-exclusive end, plus a `ShopPeriod` helper that builds one from a `DateRangePreset`; money as 2-decimal strings; `items_sold` is net (refunded units deducted on the refund date) while `sales_count` counts every non-voided sale; top products leave out net quantity ≤ 0 and show the current product name, grouped by `product_id`; `topProducts($period, 0)` throws. After the security review (0 Critical/High/Medium) three Lows were fixed in a fix pass: the summary queries run in one transaction (consistent snapshot), bounds with microseconds are rejected (an `endOfDay()` end would otherwise drop the last second), and the subquery alias `lines` (a MySQL reserved word) became `report_lines`. Work on branch `phase-7-1-sales-report` from main (not merged to main).
>
> Carry-overs: the 6.1 history summary deducts each listed sale's own refunds, while `SalesReport` deducts refunds by `refunded_at` (intentional; the two agree when sales and refunds fall in the same period). 9.1 discounts: per-product revenue comes from `sale_items.line_total` and summary revenue from `sales.total_amount`, so they diverge once sale-level discounts exist, and refunds must be pro-rated. The 6.4 duplicate-refund Medium is still open and would be deducted twice here. 6.1 `SalesTable` still duplicates the countable filter and its `toCents()` maps non-numeric values to 0. Forward guards for 7.2–7.5: every widget gets an Owner-only `canView()`, and `SalesReport` is never called from shared Inertia props, controllers, routes or an API; 7.3 maps its period filter with a closed `match`/`tryFrom()` with a default, never lets `Custom` through, rejects array values, keeps the limit a constant 10, and builds "Last 7 days" in the shop timezone through `ShopPeriod` (end = start of the next day, never `endOfDay()`); 7.2 % change compares integer cents and handles a zero or negative baseline; product names are never rendered with `->html()`; 7.5 must not run 30 `summary()` calls on the default 5-second widget poll (disable or slow the poll, or add one grouped method that splits days by shop-local date in PHP). Security Low (pre-existing, not in this diff): `ShopContext::timezone()` silently falls back to UTC if the settings query fails. The `integer()` guard is tested through reflection (unreachable through the public API). Not checked: MySQL (UNION of unsigned and negated quantities, DECIMAL strings, strict GROUP BY; SQLite only). 7 PHPStan errors remain in phase 3.5 files.

- `App\Services\SalesReport`: `summary(CarbonPeriod): array{revenue, profit, sales_count, items_sold}` and `topProducts(CarbonPeriod, int $limit)`
- Revenue/profit = non-voided sales in the period by `sold_at`, minus refunds in the period by `refunded_at`. Periods are built in the shop timezone.

**Tests** (`tests/Feature/Reports/SalesReportTest.php`):

- [x] Revenue and profit are summed correctly across several sales
- [x] Voided sales are excluded
- [x] Refunds are deducted on the refund date
- [x] The day boundary respects the shop timezone
- [x] Top products are ordered by net quantity sold (refunds deducted) and include revenue and profit

### Phase 7.2: Today's Summary Widget ✅

**Stories:** US-6.1

> Implemented: `App\Filament\Widgets\TodaySummaryWidget` (final `StatsOverviewWidget`, auto-discovered, sort 1, heading "Today", polling every 60 s, lazy loading on): four stats (Revenue, Profit, Sales count, Items sold) from `SalesReport::summary()` for `ShopPeriod::periodForPreset()` with `Today` and `Yesterday`, both built from one `now`. The % change is computed in integer cents and rounded half away from zero. Description rules: "Same as yesterday" when both days are equal, "No sales yesterday" for a zero yesterday with a non-zero today, "Yesterday: <value>" for a zero-on-a-sales-day or negative baseline, otherwise "±N% vs yesterday" with a trend icon and colour. Money goes through `Number::currency()` in `ShopContext::currency()`. Owner-only: an active Owner is checked in `canView()`, `mount()` and `getStats()` (security Lows 1-3 fixed). 19 tests in `tests/Feature/Admin/DashboardStatsTest.php`.
>
> User decisions (2026-11-23): the baseline is all of yesterday; a zero or negative yesterday shows text, never a %; polling every 60 s; a zero net yesterday on a day with sales shows "Yesterday: <value>"; the security fix pass covers Lows 1-3 only.
>
> Carry-overs: Security Low 4 (not fixed): the `(string)` casts turn a failed `Number::currency()`/`Number::format()` into an empty string. Low 5 (not fixed): the active-Owner rule is duplicated in 4 places; add `User::isActiveOwner()` and a `viewSalesReports` Gate before 7.3. 7.3-7.5 widgets must also gate `getStats()`/data methods (not only `canView()`), keep lazy loading on and keep the explicit `mount()` check. The Staff 403 on `/admin` is proven by `tests/Feature/Access/RoleAccessTest.php` (not duplicated). Inherited: 6.4 duplicate-refund Medium (deducted twice in today's figures), admin pages not `no-store` (back button after logout can show today's profit), `ShopContext::timezone()` silent UTC fallback. Currency assertions need the intl extension. Not checked: MySQL (SQLite only); the 4-card stacking at 360 px in a browser. 7 PHPStan errors remain in phase 3.5 files.

- `StatsOverviewWidget`: Today's revenue, profit, sales count and items sold, each with a % change vs yesterday. Stacks on mobile.

**Tests** (`tests/Feature/Admin/DashboardStatsTest.php`):

- [x] The widget shows today's totals from `SalesReport`
- [x] The comparison shows the correct % change vs yesterday (including when yesterday was 0)
- [x] Staff cannot see the dashboard (403 on `/admin`) (proven by `tests/Feature/Access/RoleAccessTest.php`; widget `canView()` tested in DashboardStatsTest)

### Phase 7.3: Top-Selling Products Widget ✅

**Stories:** US-6.2

> Implemented: `App\Filament\Widgets\TopProductsWidget` (final `TableWidget`, auto-discovered, sort 2, half width, lazy, polls every 60 s): top 10 products (constant limit) from `SalesReport::topProducts()` for `ShopPeriod::periodForPreset()`, columns Product / Qty / Revenue / Profit (escaped names, money in the shop currency, negative profit in red), rows keyed by product id. Period filter above the table, applied instantly: Today, Last 7 days (default, not persisted), This month; a closed resolver maps anything else to Last 7 days. New `DateRangePreset::Last7Days` + `ShopPeriod` arm (today and the 6 previous shop-local days, end = start of tomorrow), which the Sales history filter also offers. New `User::isActiveOwner()` and `viewSalesReports` Gate (AppServiceProvider); both dashboard widgets use the Gate, and `canAccessPanel`, `ManageShop` and `ReceiveStock` use `isActiveOwner()` (closes 7.2 security Low 5). Owner gate in `canView()`, `mount()` and the records closure. Tests: 30 in `tests/Feature/Admin/TopProductsWidgetTest.php`, plus `tests/Feature/Models/UserTest.php`, `tests/Feature/Support/ShopPeriodTest.php`, `tests/Unit/Enums/DateRangePresetTest.php` and a Last 7 days row in `SaleResourceListTest`.
>
> User decisions (2026-11-23): Last 7 days is a shared preset (Sales history gains it, placed after This week); one shared active-Owner rule used everywhere; default period Last 7 days, not persisted; filter always visible with instant apply; half width so 7.4 can sit beside it; no rank column; security fix pass: data-guard test (Low 1) and the Gate PHPDoc note (Info 3); the tampered-filter 500 (Low 2) accepted.
>
> Carry-overs: Security Low 2 (accepted): a malformed `tableFilters.period` shape (array value or scalar) throws a 500 inside Filament before app code runs; only the logged-in Owner can send it, nothing is persisted or shown. Never create a spatie permission named `viewSalesReports` (Gate::before would bypass the active check). Until 7.4 lands the widget stands alone on its row. 10-row limit asserted via `getTableRecords()` (`assertCountTableRecords()` does not work with non-paginated custom records). Inherited: 6.4 duplicate-refund Medium (a duplicate refund skews the ranking), admin pages not `no-store` (back button after logout can show profit), `ShopContext::timezone()` silent UTC fallback, `AppServiceProvider` production-only password rule uncovered (pre-existing). Not checked: MySQL (SQLite only); the half-width layout at 360 px in a browser. 7 PHPStan errors remain in phase 3.5 files.

- Table widget with a period filter (Today, Last 7 days, This month); top 10; columns: product, qty, revenue, profit

**Tests** (`tests/Feature/Admin/TopProductsWidgetTest.php`):

- [x] Shows products ordered by quantity for the selected period
- [x] Changing the period changes the results

### Phase 7.4: Low-Stock Widget ✅

**Stories:** US-5.2

> Implemented: `App\Filament\Widgets\LowStockWidget` (final `TableWidget`, auto-discovered, sort 3, half width beside 7.3, lazy, polls every 60 s, heading "Low stock"): up to 10 active low/out-of-stock products from `LowStockAlert::constrain()`, ordered by quantity, name, id (fixed order and limit, no pagination, sorting, search or filters). Columns Product (escaped), Category (hidden below `sm`), Qty badge (red at 0, amber when low), Threshold (own or global, `—` when settings are missing); the query selects only the shown columns (no prices). Row action: the existing `ReceiveStockAction` (link to the Receive stock page with the product preselected; all writes via `App\Actions\Stock\ReceiveStock`). Header link "View all" to the product list with the Stock filter (low + out) and quantity ascending. Owner-only via `User::isActiveOwner()` in `canView()`, `mount()` and the query closure. When shop settings are missing, it lists out-of-stock and per-product-threshold products and says the global threshold could not be read (no false all-clear). 22 tests in `tests/Feature/Admin/LowStockWidgetTest.php`.
>
> User decisions (2026-11-23): Receive stock is a link to the existing page (not a modal); access via `User::isActiveOwner()` (not the `viewSalesReports` Gate); top 10 plus "View all" (no pagination); "View all" also sorts by quantity and is always shown; extra Threshold column; Category hidden on phones; security fix pass: threshold-unavailable warning (Low 1) and column-limited query (Info 1); tampered search/grouping 500 (Low 2) accepted.
>
> Carry-overs: Security Low 2 (accepted): a malformed `tableSearch`/`tableGrouping` (e.g. an array) throws a 500 inside Filament; only the logged-in Owner can send it, nothing is persisted or shown. Following "View all" replaces the Owner's saved product-list filters (Filament URL-filter behaviour); crafted `?filters=` links can save odd filter state in the session. Resolves the 4.2 carry-over (low-stock widget entry point). Inherited: 6.4 duplicate-refund Medium, admin pages not `no-store`, 4.2 `StockReceiptPolicy` Medium. Not checked: MySQL (SQLite only); the 360 px layout in a browser. 7 PHPStan errors remain in phase 3.5 files.

- Table widget: low and out-of-stock products, lowest quantity first; row action "Receive stock"

**Tests** (`tests/Feature/Admin/LowStockWidgetTest.php`):

- [x] Lists only low/out-of-stock products, ordered by quantity ascending
- [x] Changing the global threshold changes which products appear (products with an override are unaffected)
- [x] The "Receive stock" action increases quantity, and the product drops off the list when above its threshold

### Phase 7.5: Sales Trend Chart (optional) ⬜

- Filament `ChartWidget` (built-in) showing revenue per day for the last 30 days via `SalesReport`

**Tests:**

- [ ] The chart data has 30 points, including zero-sales days

---

## Phase 8: Hardening & Release

### Phase 8.1: Activity Log Viewer ⬜

- Filament page or resource listing `activity_log` (date, user, subject, event, changes). Owner only, read-only.

**Tests** (`tests/Feature/Admin/ActivityLogTest.php`):

- [ ] Price edits, user deactivation and void/refund entries appear with old/new values
- [ ] Staff gets 403

### Phase 8.2: Mobile & UX Polish ⬜

- Verify all Filament pages and Inertia pages at a 360 px width (no horizontal scroll). The key flows are New Sale, Receive Stock and the product list.
- Optional PWA manifest + icons so the counter phone can "Add to home screen" (render hook in the Filament panel + `<link rel="manifest">` in the Inertia root view)
- No automated tests (layout-only); manual checklist

### Phase 8.3: Production Readiness ⬜

- `.env.example`: `OWNER_*` and MySQL variables; `APP_TIMEZONE`
- Deploy steps: `migrate --force`, `db:seed --class=RoleSeeder`, `OwnerSeeder`, `CategorySeeder`
- Backups: recommend `spatie/laravel-backup` (**needs approval**, not installed)
- Run the complete suite `php artisan test --compact`, `vendor/bin/pint`, Larastan and `filacheck`

**Tests:**

- [ ] Full test suite green

---

## Phase 9: Nice-to-Have (Low Priority)

### Phase 9.1: Discount per Sale ⬜

**Stories:** US-8.1

- Migration: add `subtotal_amount` decimal(10,2), `discount_type` string(10) nullable (comment `fixed, percent` → enum `DiscountType`), `discount_value` decimal(10,2) nullable and `discount_amount` decimal(10,2) default 0 to `sales`. Backfill `subtotal_amount = total_amount`.
- `RecordSale` accepts an optional discount: `total_amount = subtotal − discount`. Refunds are pro-rated by the discount ratio.
- New Sale UI: discount toggle (amount / %), with subtotal, discount and total shown
- ShopSettings `max_staff_discount_percent` (optional)

**Tests** (`tests/Feature/Sales/SaleDiscountTest.php`):

- [ ] A fixed discount reduces the total; profit uses the discounted total
- [ ] A percent discount is computed correctly with rounding to cents
- [ ] A discount greater than the subtotal is rejected
- [ ] A staff discount above the configured maximum is rejected
- [ ] A refund on a discounted sale refunds the pro-rated amount

### Phase 9.2: SKU / Barcode Lookup ⬜

**Stories:** US-8.2 (the `sku` column already exists from Phase 1.4)

- Product search (Filament list, lookup page, New Sale search) also matches the exact SKU
- `GET /sales/products/by-sku/{sku}` returns the product JSON, or 404 "Product not found"
- New Sale "Scan" button uses the phone camera (`html5-qrcode` JS library, **needs approval**) to call the endpoint and add the product to the cart

**Tests** (`tests/Feature/Sales/SkuLookupTest.php`):

- [ ] Search by exact SKU returns the product in the lookup and New Sale search
- [ ] `by-sku` returns the product for a known SKU (no `purchase_price`)
- [ ] `by-sku` returns 404 for an unknown SKU
- [ ] `by-sku` returns 404 for an archived or out-of-stock product
- [ ] The SKU must be unique on product create/edit

---

## Appendix: Story → Task Map

| Story                      | Tasks                         |
| -------------------------- | ----------------------------- |
| US-1.1 Login               | 2.1 ✅, 2.2 ✅                |
| US-1.2 Password Reset      | 2.3 ✅                        |
| US-1.3 Manage Staff        | 1.2 ✅, 2.6 ✅                |
| US-1.4 Role Access         | 2.4 ✅, 2.5 ✅, 2.9, 5.2, 5.4 |
| US-1.5 Profile             | 2.7 ✅                        |
| US-2.1 Categories          | 1.3, 3.1                      |
| US-2.2 Add Product         | 1.4, 3.2                      |
| US-2.3 Edit Product        | 3.2                           |
| US-2.4 Archive Product     | 3.3                           |
| US-2.5 Search/Filter       | 3.4                           |
| US-2.6 Staff Lookup        | 5.2                           |
| US-2.7 Import              | 3.5 ✅                        |
| US-3.1 Receive Stock       | 1.5, 4.1, 4.2 ✅              |
| US-3.2 Adjustment          | 4.3 ✅                        |
| US-3.3 Movement History    | 4.4 ✅                        |
| US-4.1 New Sale Screen     | 5.3 ✅                        |
| US-4.2 Complete Sale       | 5.1, 5.4 ✅                   |
| US-4.3 Stock Decrease      | 4.1, 5.1                      |
| US-4.4 Void                | 6.3 ✅                        |
| US-4.5 Refund              | 6.4 ✅                        |
| US-5.1 Threshold           | 1.4, 1.7, 2.8 ✅              |
| US-5.2 Low-Stock Highlight | 3.4, 5.2, 7.4 ✅              |
| US-6.1 Today's Summary     | 7.1 ✅, 7.2 ✅                |
| US-6.2 Top Sellers         | 7.1 ✅, 7.3 ✅                |
| US-6.3 Sales History       | 6.1 ✅                        |
| US-6.4 Sale Details        | 6.2 ✅                        |
| US-7.1 Shop Settings       | 1.7, 2.8 ✅                   |
| US-8.1 Discount            | 9.1                           |
| US-8.2 SKU/Barcode         | 9.2                           |
