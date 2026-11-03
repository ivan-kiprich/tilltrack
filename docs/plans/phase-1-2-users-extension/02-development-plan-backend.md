# Development Plan (backend): Phase 1.2 Users Extension

Inputs: `_brief.md` (with binding DECISIONS 1-3) and `01-business-analysis.md`.
This is a planning pass only. No project source files have been changed.

## 1. Scope after decisions

| BA item                             | Status in this phase                                                                              | Reason                                                                               |
| ----------------------------------- | ------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| FR-1 migration `is_active`          | Implement the column (backend). The index and rollback hardening are left for artisan-specialist. | Agent split rule: no DB-detail work in the development phase                         |
| FR-2 `HasRoles`, fillable, cast     | Implement                                                                                         |                                                                                      |
| FR-3 `isOwner()` / `isStaff()`      | Implement                                                                                         |                                                                                      |
| FR-4 `sales()` / `stockMovements()` | **Not implemented**                                                                               | Decision 1: added in Phases 1.5 and 1.6 alongside their models. No PHPStan baseline. |
| FR-5 factory states                 | Implement `owner()`, `staff()`, `inactive()`                                                      | Decision 2 defines behaviour, and backend tests depend on the states                 |
| FR-6 `email_verified_at = now()`    | Already present (`UserFactory::definition()`). Verify only.                                       | C-3                                                                                  |
| FR-7 model default                  | Implement `$attributes = ['is_active' => true]`                                                   | Decision 3                                                                           |

No HTTP endpoints, controllers, Form Requests, policies, routes or Inertia pages are in scope (BA: "API contract sketch: None"). Login gating is Phase 2.2 and access control is Phase 2.4.

## 2. Environment facts (verified)

- Laravel 13.33, PHP 8.5, Pest 5.2, Larastan 3.12 (level 7 over `app/`, `database/`, `config/`, `routes/`, `bootstrap/app.php`).
- spatie/laravel-permission 8.3.0. `hasRole()` accepts a `BackedEnum` and compares `->value` against role names. `Role::findOrCreate(BackedEnum|string, ?guard)` is idempotent. `syncRoles()` detaches the current roles and then `assignRole()`. `assignRole()` calls `unsetRelation('roles')`, so a subsequent `hasRole()` reloads the relation, which means no stale in-memory state after the factory callbacks run.
- Tests: SQLite in-memory, `CACHE_STORE=array`, and `RefreshDatabase` applied only to `tests/Feature`. The spatie cache is per-process array storage. Spatie clears it on role save, so the stale-cache trap from BA G-2 does not apply. We will still verify this with the "no duplicate rows across two creates" test.
- `User` uses attribute-style `#[Fillable]` / `#[Hidden]` and a `casts()` method. It is `final` and uses `declare(strict_types=1)`. Laravel 13 has no attribute for `$attributes` defaults, so we use the property.
- `.ai/rules` does not exist, so no extra rule files apply.
- `HandleInertiaRequests` shares `auth.user => $request->user()` (the full serialized model). See Risk R-3.

## 3. Files

### Create

| File                                                                     | Purpose                                                                                                                                                  | How                                                                                      |
| ------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- |
| `database/migrations/YYYY_MM_DD_HHMMSS_add_is_active_to_users_table.php` | Adds `users.is_active` boolean, not null, default `true`, placed `->after('password')` (ignored by SQLite, applies on MySQL). `down()` drops the column. | `php artisan make:migration add_is_active_to_users_table --table=users --no-interaction` |
| `tests/Feature/Models/UserTest.php`                                      | Pest feature tests for the model helpers, defaults, cast and factory states (see section 6)                                                              | `php artisan make:test --pest Models/UserTest --no-interaction`                          |

### Modify

| File                                 | Change                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| ------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `app/Models/User.php`                | (1) `use HasRoles` (`Spatie\Permission\Traits\HasRoles`) next to `HasFactory, Notifiable`. (2) `#[Fillable(['name', 'email', 'password', 'is_active'])]`. (3) `'is_active' => 'boolean'` in `casts()`. (4) `protected $attributes = ['is_active' => true];` with PHPDoc `@var array<string, mixed>`. (5) `isOwner(): bool` returns `$this->hasRole(Role::Owner)`, and `isStaff(): bool` returns `$this->hasRole(Role::Staff)`. Each has a PHPDoc summary saying it checks role membership only and does not consider `is_active`. (6) Class PHPDoc gets `@property bool $is_active` and `@property-read \Illuminate\Database\Eloquent\Collection<int, \Spatie\Permission\Models\Role> $roles`. Import `App\Enums\Role`. The spatie model is referenced only in the docblock, so we use its FQCN there or alias it as `SpatieRole` to avoid the name clash. |
| `database/factories/UserFactory.php` | (1) Add `'is_active' => true` to `definition()`, so the factory output is explicit and independent of the DB default. (2) `inactive(): static` returns `state(['is_active' => false])`. (3) `owner(): static` returns `$this->withRole(Role::Owner)`, and `staff(): static` returns `$this->withRole(Role::Staff)`. (4) `private function withRole(Role $role): static` returns `$this->afterCreating(fn (User $user) => $user->syncRoles(PermissionRole::findOrCreate($role->value, 'web')))`. Imports: `App\Enums\Role` and `Spatie\Permission\Models\Role as PermissionRole`. Each public state gets a PHPDoc summary in the existing style ("Indicate that the user ...").                                                                                                                                                                             |

### Not touched

- `database/seeders/DatabaseSeeder.php`. Phase 1.8 handles it.
- `config/permission.php`, `.env*`, `phpstan.neon`.
- Any frontend types (`resources/js/types/auth.ts`). Adding `is_active` is covered by the existing `[key: string]: unknown`. Adding a typed field is up to the frontend agent (see section 7).

## 4. Implementation order

1. `make:migration` and write the column stub (default `true`, not null). Needed first because the model default and the tests depend on it.
2. `User` model: trait, fillable, cast, `$attributes`, helpers, PHPDoc.
3. `UserFactory`: `is_active` in the definition, the `inactive()`, `owner()` and `staff()` states, and the private `withRole()` helper.
4. `tests/Feature/Models/UserTest.php`.
5. Run `vendor/bin/pint --dirty --format agent`, `vendor/bin/phpstan analyse`, `php artisan test --compact tests/Feature/Models/UserTest.php`, then the non-regression tests `tests/Feature/Auth`, `tests/Feature/Settings` and `tests/Unit/Enums/RoleTest.php`.

## 5. Design decisions

1. **Helpers call `hasRole(BackedEnum)`, not string literals.** Spatie 8.3 supports enums natively, which satisfies acceptance criterion 5 (no `'owner'`/`'staff'` literals in `User`). The helpers do not check `is_active`. Consumers combine the two explicitly, for example `isOwner() && $user->is_active` in Phase 2.4.
2. **The factory creates the role with `findOrCreate($role->value, 'web')` and then calls `syncRoles`** (Decision 2). This works on an empty DB and never duplicates rows. Because `afterCreating` callbacks run in order and `syncRoles` replaces the role set, the last state wins (`->owner()->staff()` gives staff only). On `make()`, `afterCreating` does not run, so no role and no error (E-5). The guard is explicitly `'web'` to match `config/auth.php` and Filament (E-9).
3. **The `is_active` default is set in three places:** the DB default backfills existing rows (E-6), the model `$attributes` makes `User::create()` return `true` without a refresh (Decision 3, G-1), and the factory definition keeps generated data explicit. `is_active` is fillable as the spec requires. Current write paths stay safe: `ProfileController` fills only validated `name`/`email`, and `CreateNewUser` and `SecurityController` pass explicit keys.
4. **Name clash handling.** The enum keeps the short name `Role` everywhere. The spatie model is aliased as `PermissionRole` in the factory and appears only as an FQCN in the `User` docblock.
5. **Migration split with artisan-specialist.** Backend writes the minimal working column so tests pass in the development phase. artisan-specialist adds `->index()` and makes `down()` drop the index before the column (the SQLite constraint, E-6).

## 6. Tests (`tests/Feature/Models/UserTest.php`, Pest, `RefreshDatabase` via Pest.php)

- `User::create([...])` without `is_active` returns `is_active === true` with no refresh (FR-7).
- Setting `is_active = false`, saving and calling `fresh()` returns `is_active === false` as a strict bool (FR-2 cast).
- `User` uses the `HasRoles` trait (`class_uses_recursive`).
- Helper truth table as a dataset: owner (`isOwner` true, `isStaff` false), staff (false, true), no role (false, false), inactive owner (`isOwner` true).
- `owner()` on an empty `roles` table creates exactly one `owner` role row with guard `web`, and the user has exactly the `owner` role.
- Two `staff()` users leave `PermissionRole::where('name', 'staff')->count() === 1`.
- `staff()->inactive()` produces a user that is staff and inactive.
- `owner()->staff()` produces staff only (`getRoleNames()` equals `['staff']`).
- The default factory user is active, has a non-null `email_verified_at` and no roles.
- `owner()->make()` throws nothing, is not persisted, and has no roles.

Schema-level assertions (column type/default/index, rollback) are left for artisan-specialist in `tests/Feature/Database/SchemaTest.php`. See section 8.

## 7. Backend contract for the frontend agent

- **No new `Inertia::render` calls and no new routes.**
- Shared prop `auth.user` (from `HandleInertiaRequests`, unchanged) now also serializes `is_active: boolean`. `roles` is **not** included unless the relation was loaded earlier in the request (see R-3). No frontend work is required in this phase. Optionally, the frontend agent may add `is_active: boolean` to `resources/js/types/auth.ts`. `auth.user.is_owner` is planned for Phase 2.9 and is not added here.

## 8. Handoff to artisan-specialist (database phase)

- Add `->index()` to `users.is_active` in the new migration. `down()` must call `dropIndex(['is_active'])` before `dropColumn('is_active')`.
- Verify `migrate:rollback --step=1` then `migrate` on SQLite, and that existing rows backfill to `true`.
- `UserFactory` states `owner()`, `staff()` and `inactive()` are already implemented by backend. Review them only. Do not re-implement them.
- Add the users section of `tests/Feature/Database/SchemaTest.php`: the column exists, is boolean, not null, default true and indexed, and each `UserFactory` state creates a valid record.
- `DatabaseSeeder` and `RoleSeeder` stay untouched (Phase 1.8).

## 9. Skills to invoke during implementation

`laravel:laravel-conventions`, `laravel:eloquent-patterns`, `php-foundation:php-conventions`, `php-foundation:php-testing`, `php-foundation:composer-tooling` (only to confirm package versions, no dependency changes). Use Boost `search-docs` for "model default attribute values" and "factory callbacks afterCreating" if anything is unclear.

## 10. Risks and edge cases

- **R-1 PHPStan:** `HasRoles` generics on a `final` model under Larastan level 7. `hasRole()` has an untyped `$roles` param, so enum passing is fine. `$attributes` may need `@var array<string, mixed>`. Treat new warnings as blockers only if they come from our code.
- **R-2 `afterCreating` closure typing:** the closure must be typed `fn (User $user): User` (or `void` with braces) for PHPStan level 7. `syncRoles` returns `static`.
- **R-3 Inertia payload leak (future):** `hasRole()` calls `loadMissing('roles')`, so if Phase 2.x middleware calls `isOwner()` before `HandleInertiaRequests::share`, the whole `roles` relation (with pivot) is serialized into `auth.user`. Not triggered in this phase. Flag it for Phase 2.9, which should share an explicit user array instead.
- **R-4 Mass assignment:** `is_active` is now fillable. Future user Form Requests (Phase 2.6) must whitelist it for Owner only.
- **E-1 A user with both roles** is only possible through manual DB edits. Both helpers return true. This is documented in the helper PHPDoc (consumers check `isOwner()` first) and is not prevented.
- **E-2 A user with no role** (the existing seeder's "Test User", `CreateNewUser`): both helpers return false. The redirect is decided in Phase 2.2.
- **Non-regression:** `CreateNewUser` users now get `is_active = true` via the model default. Auth and Settings suites must stay green.

---

## Approval amendments (user-approved at the plan gate; these OVERRIDE the plan above)

1. **Complete migration now:** backend writes the full `add_is_active_to_users_table` migration, including `->index()` on `is_active` and a `down()` that drops the index before dropping the column (SQLite-safe). Nothing about the migration is left to the database phase except verification.
2. **No tests in the development phase:** do NOT create `tests/Feature/Models/UserTest.php` or any other test file. All test writing belongs to the QA phase. Keep the test list above only as input for QA.
