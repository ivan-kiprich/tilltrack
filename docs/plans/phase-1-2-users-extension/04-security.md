# Security Review: Phase 1.2 Users Extension

Scope: uncommitted changes on `phase-1-2-users-extension`.

- `app/Models/User.php`
- `database/factories/UserFactory.php`
- `database/migrations/2026_09_30_002429_add_is_active_to_users_table.php`
- `tests/Feature/Models/UserTest.php`

Also reviewed, because they write to or serialize `User`: `ProfileController`, `ProfileUpdateRequest` / `ProfileValidationRules`, `CreateNewUser`, `ResetUserPassword`, `SecurityController`, `HandleInertiaRequests`, `routes/web.php`, `routes/settings.php`, `config/fortify.php`, `config/permission.php`, `DatabaseSeeder`.

## Summary

- Critical: 0
- High: 0
- Medium: 2 (documented as recommendations, both already planned in Phase 2)
- Out of scope (Low/Info): 4

No code changes were made.

## Critical findings (FIXED)

None.

## High findings (FIXED)

None.

### Verified: `is_active` mass assignment cannot be abused through existing write paths

`is_active` is now in `#[Fillable]` (`app/Models/User.php:34`). Every current write path was checked:

| Write path                                                                               | Input source                                                                                                   | Can set `is_active`?                            |
| ---------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------- | ----------------------------------------------- |
| `ProfileController::update` (`app/Http/Controllers/Settings/ProfileController.php:35`)   | `$request->validated()`. The rules in `ProfileValidationRules::profileRules()` return only `name` and `email`. | No. `validated()` drops keys that have no rule. |
| `CreateNewUser::create` (`app/Actions/Fortify/CreateNewUser.php:29`)                     | Explicit array: `name`, `email`, `password`                                                                    | No                                              |
| `SecurityController::update` (`app/Http/Controllers/Settings/SecurityController.php:34`) | Explicit array: `password`                                                                                     | No                                              |
| `ResetUserPassword::reset` (`app/Actions/Fortify/ResetUserPassword.php:27`)              | `forceFill` with explicit `password` only                                                                      | No                                              |

Roles come from the `HasRoles` trait and are a relation, not a column, so `fill()` cannot assign them. There is no `$request->all()`, `$guarded = []`, or unvalidated `fill()` anywhere in `app/`.

## Medium recommendations (NOT FIXED)

### 1. `is_active` is stored but not enforced at login or on existing sessions (`app/Providers/FortifyServiceProvider.php`, no middleware yet)

**Issue:** The column exists, and its documented purpose is "deactivated users cannot log in" (US-1.3). Nothing reads it yet. There is no `Fortify::authenticateUsing()` check and no middleware on authenticated routes. Right now a user with `is_active = false` can still:

- log in with a password,
- continue an existing session,
- come back through a remember-me cookie.

**Exploit condition:** Someone treats this phase as "deactivation works" and deactivates an account before Phase 2.2 ships, for example through tinker or SQL. The deactivated person keeps full access. No UI can deactivate users yet, so this cannot be exploited today.

**Recommended fix (already planned in Phase 2.2):**

- `Fortify::authenticateUsing()` rejects inactive users with the same generic credentials error, so the response does not reveal whether an account exists.
- An `EnsureUserIsActive` middleware on every authenticated route group and on the Filament panel logs the user out, invalidates the session, and regenerates the CSRF token. This also covers remember-me, because the check runs on every request.
- When an account is deactivated in Phase 2.6, rotate `remember_token`, and delete that user's rows in the `sessions` table if the database session driver is used.
- Add tests for each of these, as the Phase 2.2 checklist already lists.

**Why deferred:** This is out of scope for Phase 1.2, which is schema and model only. Phase 2.2 is the tracked owner. **Ordering constraint:** Phase 2.2 must merge before Phase 2.6 ships the activate/deactivate toggle.

### 2. Public registration is open, and new accounts now default to active (`config/fortify.php:148`, `app/Models/User.php:46-48`)

**Issue:** `Features::registration()` is still enabled. With `$attributes = ['is_active' => true]` and the DB default `true`, anyone on the internet can create an active account (no role) through `POST /register`. The only gates today are `auth` and `verified`, and those protect nothing sensitive yet. Any future business route gated only by `auth`/`verified` instead of a role or policy would be reachable by self-registered strangers.

**Recommended fix (already planned in Phase 2.1 and 2.4):** Remove `Features::registration()` and `Features::emailVerification()` (Phase 2.1). Put every business route behind role middleware or policies (Phase 2.4).

**Why deferred:** This existed before this change; the new default does not make it worse. It is tracked in Phase 2.1. **Ordering constraint:** Phases 2.1 and 2.4 must merge before any product, sale, or stock route is exposed.

## Out of scope

- **Low: `is_active` in fillable is a latent mass-assignment risk.** It is safe today (see the table above). Hardening: add a regression test that `PATCH /settings/profile` with `is_active=false` (or `true`) leaves the value unchanged. In Phase 2.6, only change activation through the Filament toggle or a dedicated `activate()`/`deactivate()` method. Never use `$request->all()` on `User`.
- **Low: the `auth.user` shared prop serializes the whole model** (`app/Http/Middleware/HandleInertiaRequests.php:44`). It now includes `is_active`, which is harmless because it is the user's own data. Once anything in a request loads `roles` (for example `isOwner()` in middleware), the props will also contain a `roles[]` array with pivot data, including the FQCN `model_type`. Consider an explicit prop shape (`id`, `name`, `email`, `role`, ...) instead of the raw model. `#[Hidden]` already covers `password`, the 2FA secret and recovery codes, and `remember_token`.
- **Info: `isOwner()`/`isStaff()` ignore `is_active` by design**, and the PHPDoc says so. Phase 2.4 policies and `canAccessPanel()` must combine role and `is_active` (the plan already specifies `isOwner() && is_active`), or rely on the Phase 2.2 middleware.
- **Low (pre-existing): `DatabaseSeeder` creates `test@example.com` with the password `password`.** That account is now active and verified. Make sure this seeder never runs in production. Revisit it when the Phase 1.8 seeders are written.

### Checks performed with no findings

- **A03 Injection:** no raw SQL, `DB::raw`, `whereRaw`, or `DB::statement` in the changes. The migration uses only Schema Builder.
- **A02 Crypto:** the `password` cast is still `hashed`. The factory's `Hash::make('password')` and `encrypt('secret')` are test-only.
- **A05 Misconfiguration:** `.env`, `.env.backup` and `.env.production` are in `.gitignore`. `.env.example` has `APP_DEBUG=true` with `APP_ENV=local` (a local template, unchanged). In `config/permission.php`, `display_role_in_exception` and `display_permission_in_exception` are `false` and `teams` is `false`. No hardcoded credentials.
- **A06 Components:** no dependency changes. `spatie/laravel-permission` 8.3.0 (newly used through `HasRoles`) has no published GitHub security advisories.
- **A08 / CSRF:** no route changes. `routes/settings.php` is required from `routes/web.php`, so it gets the web middleware (CSRF).
- **A09 Logging:** nothing sensitive is logged. Audit logging of deactivation is planned in Phase 2.6 (activity log).
- **A10 SSRF:** not applicable.
- **Tests:** `tests/Feature/Models/UserTest.php` does not depend on insecure behavior.
- **Factory:** `PermissionRole::findOrCreate($role->value, 'web')` plus `syncRoles()` only runs from factories (tests and seeders), never from request input.
