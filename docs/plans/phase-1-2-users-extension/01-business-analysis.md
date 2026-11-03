# Business Analysis: Phase 1.2 Users Extension

## Executive summary

We are extending the existing starter-kit `users` table and `User` model so the rest of the system can rely on two things: an account activation flag (`is_active`) and role membership (`owner` / `staff`) through `spatie/laravel-permission`, backed by the existing `App\Enums\Role`. The factory also gets role and activation states, so later phases (2.2 login gating, 2.4 access control, 2.6 staff management, 1.8 seeders) can build on stable model helpers and test fixtures. This phase is foundation only. Login gating, middleware, policies and UI are **out of scope**. They belong to Phases 2.2, 2.4 and 2.6.

Note: the `grill-me` interview step was not run (no skill invocation tool was available in this subagent context). The open questions below replace it and should go to the user.

## Sources

| ID  | Source                                                                                                      |
| --- | ----------------------------------------------------------------------------------------------------------- |
| S1  | `docs/plans/phase-1-2-users-extension/_brief.md`                                                            |
| S2  | `docs/project-phases.md` lines 65-79 (Phase 1.2)                                                            |
| S3  | `docs/project-phases.md` Architecture Decisions + Phase 1 general conventions (lines 11-51)                 |
| S4  | `docs/project-phases.md` Phases 1.5, 1.6 (StockMovement, Sale), 1.8 (RoleSeeder), 2.2, 2.4, 2.6 (consumers) |
| S5  | `docs/user-stories.md` US-1.1, US-1.3, US-1.4                                                               |
| S6  | `AGENTS.md` (Laravel Boost conventions: Pest, Pint, PHPDoc, explicit return types, factories for models)    |
| S7  | Codebase scan (listed in "Codebase context")                                                                |

## Functional requirements

| #    | Requirement                                                                                                                                                                                                                                | Source                         | Codebase status                                                                                                                     |
| ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------- |
| FR-1 | Add a new migration `add_is_active_to_users_table` that adds `is_active` boolean, default `true`, indexed, to `users`. It must be reversible (`down` drops the index and the column).                                                      | S1, S2                         | New. `users` created in `0001_01_01_000000_create_users_table.php`; no `is_active` yet.                                             |
| FR-2 | `User` uses spatie `HasRoles`. `is_active` is mass-assignable and cast to `boolean`.                                                                                                                                                       | S1, S2, S3                     | `User` has `#[Fillable(['name','email','password'])]` attribute-style fillable and a `casts()` method. HasRoles is not present yet. |
| FR-3 | `User::isOwner(): bool` and `User::isStaff(): bool` are role-membership checks that use `App\Enums\Role` cases (not string literals). They do **not** consider `is_active`; Phase 2.4 combines them explicitly (`isOwner() && is_active`). | S1, S2, S4 (2.4)               | `App\Enums\Role` exists (`Owner='owner'`, `Staff='staff'`, `label()`). The installed spatie v8 `hasRole()` accepts `BackedEnum`.    |
| FR-4 | `User::sales()` (HasMany Sale via `user_id`, i.e. "recorded by") and `User::stockMovements()` (HasMany StockMovement via `user_id`).                                                                                                       | S1, S2, S4 (1.5, 1.6)          | **Blocked**: `App\Models\Sale` and `App\Models\StockMovement` do not exist yet. See conflict C-1.                                   |
| FR-5 | `UserFactory` states: `owner()` and `staff()` assign the matching role in `afterCreating`; `inactive()` sets `is_active = false`.                                                                                                          | S1, S2                         | Factory exists with `unverified()` and `withTwoFactor()` states. Role rows are not seeded until Phase 1.8, so see C-2.              |
| FR-6 | `UserFactory` default sets `email_verified_at = now()`.                                                                                                                                                                                    | S2                             | **Already done** (`UserFactory::definition()` line 32). No change needed; only verify it.                                           |
| FR-7 | Model defaults: the default factory state and a freshly created `User` report `is_active === true`.                                                                                                                                        | Implied by S2 (default `true`) | Gap. The DB default alone leaves the in-memory attribute unset after `create()`. See E-3.                                           |

## Non-functional requirements

- **Performance**: The `is_active` index is required by the spec (S2). On a two-role, small-shop dataset it has negligible benefit but is harmless. Keep it as specified. Role checks in `isOwner()`/`isStaff()` should not cause N+1 queries when called repeatedly in one request (spatie loads the `roles` relation once per model instance).
- **Security**:
    - `is_active` becomes fillable. Every current write path must stay safe from privilege tampering: `ProfileController@update` uses `fill($request->validated())` (only `name`/`email` are validated, so it is safe). `CreateNewUser` passes explicit keys (safe). Any future FormRequest for users must not accept `is_active` from non-Owner users.
    - Roles must never be mass-assignable or derived from request input in this phase.
    - The role name is not exposed in exceptions (`display_role_in_exception` = false, already set).
- **Compliance/Audit**: User activity logging is scoped to Phase 2.6. Do **not** add `LogsActivity` to `User` in this phase.
- **Static analysis**: PHPStan (Larastan) is at level 7 over `app/` and `database/`. New relations need generic return-type PHPDoc (`HasMany<Sale, $this>`), and the `@property bool $is_active` docblock must be added.
- **Conventions (S6)**: `declare(strict_types=1)`, `final` classes, explicit return types, PHPDoc over inline comments, `php artisan make:migration --no-interaction`, Pint on dirty files.

## User stories (Gherkin)

### Story 1: Account activation flag persists

**As an** Owner
**I want** every user account to carry an active/inactive flag that defaults to active
**So that** I can later block a staff member's access without deleting their history (US-1.3)

**Acceptance criteria:**

- Given the migrations have run, When I inspect the `users` table, Then it has a non-null boolean `is_active` column with default `true` and an index.
- Given an existing user row created before the migration, When the migration runs, Then that user's `is_active` is `true`.
- Given a user created through `User::create()` without `is_active`, When I read `$user->is_active` (without refreshing), Then it is boolean `true`.
- Given a user, When I set `is_active` to `false` and save, Then reloading the user returns boolean `false` (cast, not `0`).
- Given the migration is rolled back, Then the `is_active` column and its index are removed and existing tests still pass.

### Story 2: Role helpers on the user

**As a** developer building access control (Phases 2.2/2.4)
**I want** `isOwner()` and `isStaff()` helpers backed by `App\Enums\Role`
**So that** role checks are consistent and typo-proof across policies, middleware and the Filament panel

**Acceptance criteria:**

- Given a user with the `owner` role, When I call `isOwner()`, Then it returns `true` and `isStaff()` returns `false`.
- Given a user with the `staff` role, When I call `isStaff()`, Then it returns `true` and `isOwner()` returns `false`.
- Given a user with no role, When I call either helper, Then both return `false`.
- Given an inactive owner, When I call `isOwner()`, Then it returns `true` (activation is checked separately).

### Story 3: Factory states for roles and activation

**As a** developer writing tests
**I want** `User::factory()->owner()`, `->staff()` and `->inactive()` states
**So that** feature tests can create role-specific and deactivated users in one line

**Acceptance criteria:**

- Given an empty `roles` table (no RoleSeeder run), When I create `User::factory()->owner()->create()`, Then the user has exactly the `owner` role and no error is thrown.
- Given the `staff` role already exists, When I create two users with `->staff()`, Then no duplicate `staff` role row is created.
- Given `User::factory()->inactive()->create()`, Then `is_active` is `false`.
- Given `User::factory()->staff()->inactive()->create()`, Then the user is staff **and** inactive (the states compose).
- Given `User::factory()->create()` (default), Then `is_active` is `true`, `email_verified_at` is not null, and the user has no role.
- Given `User::factory()->owner()->make()` (not persisted), Then no exception is thrown and no role is attached.

### Story 4: Users own their sales and stock movements

**As an** Owner
**I want** each user linked to the sales they recorded and the stock movements they caused
**So that** later reports and the "users with sales are never hard-deleted" rule (Phase 2.6) can rely on these relations

**Acceptance criteria:**

- Given a user who recorded N sales, When I access `$user->sales`, Then it returns exactly those N `Sale` models (by `user_id`, not `voided_by`).
- Given a user who caused M stock movements, When I access `$user->stockMovements`, Then it returns exactly those M movements.
- These criteria are only verifiable once Phases 1.5/1.6 land (see C-1).

## Data model sketch

- **users** (existing, extended)
    - `id`, `name`, `email` (unique), `email_verified_at`, `password`, `two_factor_*`, `remember_token`, timestamps
    - **new** `is_active` boolean NOT NULL default `true`, indexed
- **roles / model_has_roles** (existing spatie tables, `teams = false`, guard `web`)
    - `User` 1..* `roles` via polymorphic `model_has_roles` (`model_type` = the User morph alias/FQCN, `model_id`)
    - Role names: `owner`, `staff` (from `App\Enums\Role` values)
- **Relations added to User**
    - `sales()`: User 1..* Sale (`sales.user_id`, restrictOnDelete, per Phase 1.6)
    - `stockMovements()`: User 1..* StockMovement (`stock_movements.user_id`, nullable, nullOnDelete, per Phase 1.5)
    - Not in scope: `voidedSales()` (`sales.voided_by`), `stockReceipts()`, `saleRefunds()`. Phases 1.5/1.6 may add them.

## API contract sketch

None. This phase has no HTTP endpoints. Consumers are:

- Phase 2.2: `Fortify::authenticateUsing()` reads `is_active`; `LoginResponse` uses `isOwner()`/`isStaff()`
- Phase 2.4: `canAccessPanel()` = `isOwner() && is_active`; spatie `role` middleware
- Phase 2.6: Filament `UserResource` toggles `is_active`, assigns `Role::Staff`
- Phase 2.9: shared prop `auth.user.is_owner`

## Codebase context (for the dev phase)

| Area                  | Location                                                                                                                                | Notes                                                                                                                                                                                                                                                         |
| --------------------- | --------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| User model            | `app/Models/User.php`                                                                                                                   | `final`, `declare(strict_types=1)`, uses **attribute-style** `#[Fillable]` / `#[Hidden]` and a `casts()` method. Class PHPDoc lists `@property` for every column. Add `is_active` there. Still implements `MustVerifyEmail` (removed in Phase 2.1, not here). |
| Factory               | `database/factories/UserFactory.php`                                                                                                    | `final`, static cached password, existing states `unverified()`, `withTwoFactor()` with PHPDoc summaries. Follow the same style.                                                                                                                              |
| Role enum             | `app/Enums/Role.php`                                                                                                                    | Pure string-backed enum with `label()`. Unit-tested in `tests/Unit/Enums/RoleTest.php`.                                                                                                                                                                       |
| Name clash            | `App\Enums\Role` vs `Spatie\Permission\Models\Role`                                                                                     | Both are called `Role`. Any file that needs both (the factory, if it creates roles) must alias one of them.                                                                                                                                                   |
| Spatie config         | `config/permission.php`                                                                                                                 | v8.3, `teams=false`, default models, cache 24h on the `default` store. The installed `HasRoles::assignRole()/hasRole()` accept `BackedEnum`. `assignRole()` throws `RoleDoesNotExist` if the row is missing.                                                  |
| Permission migration  | `database/migrations/2026_09_28_000622_create_permission_tables.php`                                                                    | Already present                                                                                                                                                                                                                                               |
| Seeder                | `database/seeders/DatabaseSeeder.php`                                                                                                   | Creates "Test User" with no role. Phase 1.8 replaces it; it is not touched here.                                                                                                                                                                              |
| Tests                 | `tests/Pest.php`                                                                                                                        | Feature tests use `RefreshDatabase`; Unit tests do **not**. Model/factory tests must go under `tests/Feature/` (Phase 1 plan names `tests/Feature/Database/SchemaTest.php`).                                                                                  |
| Static analysis       | `phpstan.neon`                                                                                                                          | Larastan, level 7, covers `app/` and `database/`                                                                                                                                                                                                              |
| Mass-assignment paths | `ProfileController@update` (`fill($request->validated())`), `CreateNewUser` (explicit keys), `SecurityController` (explicit `password`) | All safe after `is_active` becomes fillable                                                                                                                                                                                                                   |
| Rules dir             | `.ai/rules`                                                                                                                             | Does not exist, so no extra rules apply                                                                                                                                                                                                                       |

## Conflicts and gaps

- **C-1 (blocking): relations reference models that don't exist.** `sales()` and `stockMovements()` need `App\Models\Sale` / `App\Models\StockMovement` (Phases 1.5/1.6). If the relations are added now, PHPStan level 7 will flag the unknown classes, and any test that touches the relations will fail. Options:
    - (a) Defer both relations to Phases 1.5/1.6, where each phase adds its inverse. This is the recommended option.
    - (b) Add them now with class references and accept a temporary PHPStan baseline/ignore.
    - (c) Reorder, so that 1.2 is implemented after 1.5/1.6.
      Needs a stakeholder decision.
- **C-2: factory role states vs the Phase 1.8 seeder.** `assignRole()` fails when the role row is missing, and roles are only seeded in Phase 1.8. So the factory states must make sure the role exists (idempotent find-or-create for the `web` guard) or tests must seed roles globally. The first option is self-contained and matches Story 3.
- **C-3: duplication.** FR-6 (`email_verified_at = now()`) already exists in the factory, so no work is needed.
- **G-1: default reflected on the in-memory model.** The DB default does not populate `$user->is_active` after `create()` until `refresh()`. Consumers in the same request (e.g. `canAccessPanel()` just after creation, or Filament create flows) would see `null`. A model-level attribute default (or an explicit factory definition value) closes this gap. FR-7 captures it.
- **G-2: spatie permission cache in tests.** Roles created during a test are cached on the `default` cache store. Normally `RefreshDatabase` plus spatie's automatic cache flush on role create is enough, but a stale cache across tests is a known trap. The dev phase should verify this.
- **G-3: Phase 1 test file.** The plan's `SchemaTest.php` covers "each factory (incl. all states) creates a valid record". The user-factory portion should be delivered in this phase.

## Edge cases & error scenarios

- E-1: A user with **both** roles (only possible through manual DB edits; the Phase 2.6 UI prevents it). `isOwner()` and `isStaff()` would both return `true`. Consumers must check `isOwner()` first. Document this; do not prevent it here.
- E-2: A user with **no** role (the existing "Test User", starter-kit registration via `CreateNewUser`). Both helpers return `false`. Phase 2.2 must decide the redirect (out of scope).
- E-3: `create()` without `is_active`. See G-1.
- E-4: `->owner()->staff()` chained. The result is a user with both roles; tests should avoid it. Whether the later state should _replace_ the role is an open question.
- E-5: `make()` vs `create()`: `afterCreating` does not run on `make()`, so no role is attached and there is no error.
- E-6: Migration on existing production rows. The NOT NULL column with default `true` backfills existing rows, and MySQL/SQLite both handle `ADD COLUMN ... DEFAULT`. On SQLite, dropping an indexed column in `down()` requires the index to be dropped first.
- E-7: Deactivated user with an active session. Nothing here enforces this; it is handled by Phase 2.2 middleware.
- E-8: Deleting a user who has sales. The FK `restrictOnDelete` (Phase 1.6) prevents it. The `stock_movements.user_id` FK uses `nullOnDelete`. No behaviour change in this phase.
- E-9: Role guard mismatch. Roles created without an explicit guard default to `web`, which matches the User guard (Filament uses the same `web` guard per S3).

## Verifiable acceptance criteria (tied to FRs)

1. FR-1: `Schema::hasColumn('users','is_active')` is true. The column is boolean, non-null, default true, and has an index. `migrate:rollback --step=1` removes it cleanly.
2. FR-1: Existing users present before the migration read `is_active === true` afterwards.
3. FR-2: `in_array(HasRoles::class, class_uses_recursive(User::class))`. `is_active` is fillable and `$user->is_active` is a PHP `bool`.
4. FR-3: The owner/staff/no-role/inactive-owner truth table from Story 2 passes.
5. FR-3: The helpers reference `App\Enums\Role` cases, with no `'owner'`/`'staff'` string literals in `User`.
6. FR-5: `owner()`/`staff()` work with an empty `roles` table, never duplicate role rows, and compose with `inactive()`.
7. FR-5/FR-6: The default factory user is active, verified and has no role.
8. FR-7: `User::create([...])->is_active === true` without refresh.
9. FR-4 (if not deferred): `$user->sales` / `$user->stockMovements` return only that user's records.
10. Non-regression: the existing suites `tests/Feature/Auth/*`, `tests/Feature/Settings/*` and `tests/Unit/Enums/RoleTest.php` stay green. `vendor/bin/pint --dirty` and PHPStan level 7 pass.

## Risks & dependencies

- **Dependency on Phases 1.5/1.6** for FR-4 (C-1).
- **Dependency on Phase 1.8** for production role rows. The factory must not depend on it (C-2).
- **Risk**: making `is_active` fillable widens the mass-assignment surface for future user forms. Mitigate this through FormRequest whitelisting in Phase 2.6.
- **Risk**: the enum and model are both named `Role`, so imports can be confused. Alias explicitly.
- **Risk**: spatie cache staleness in tests (G-2).

## Open questions for stakeholders

1. **Relations `sales()` / `stockMovements()`**: defer them to Phases 1.5/1.6 (recommended), or add them now and accept temporary PHPStan/test gaps? (C-1)
2. **Factory role states when the role row is missing**: should `owner()`/`staff()` create the role if it is missing (self-contained, recommended), or should tests be required to run `RoleSeeder` first (which would pull part of Phase 1.8 forward)? Also, should chaining `->owner()->staff()` replace the role or add it?
3. **`is_active` default on the model**: is adding a model-level `is_active = true` default in scope (recommended, G-1), or should we rely on the DB default only?

## Estimated complexity

**small**: one additive migration, model trait/casts/helpers, three factory states, and one feature test file. Complexity rises only if C-1 is resolved by adding the relations early.
