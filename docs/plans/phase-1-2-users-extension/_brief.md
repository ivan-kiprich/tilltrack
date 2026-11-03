# Brief

Implement **Phase 1.2: Users Extension** from `docs/project-phases.md` (lines 65–79).

Original request: "read phase 1.2 from @docs/project-phases.md and work on it"

Scope per the phases doc:

- Migration `add_is_active_to_users_table`: `is_active` boolean, default `true`, indexed (deactivated users cannot log in, US-1.3).
- Model `User`: add spatie `HasRoles` trait; `is_active` in fillable/casts; helpers `isOwner(): bool` / `isStaff(): bool` (backed by `App\Enums\Role`); relations `sales()` and `stockMovements()`.
- `UserFactory`: states `owner()`, `staff()` (assign role in `afterCreating`), `inactive()`; default `email_verified_at = now()`.

Context: Phase 1.1 enums exist in `app/Enums/` (incl. `Role`). `Sale` and `StockMovement` models do not exist yet (Phases 1.5/1.6). Roles table rows are seeded in Phase 1.8 (`RoleSeeder`).

## Decisions (user, after business analysis)

1. **Relations deferred:** do NOT add `User::sales()` / `User::stockMovements()` in this phase. Each is added in Phase 1.5 / 1.6 together with its model. No PHPStan baseline.
2. **Factory creates the role:** `owner()` / `staff()` states in `afterCreating` call `Role::findOrCreate(<name>, 'web')` and then `syncRoles()`. They work on an empty DB, never duplicate role rows, and the last state wins (`->owner()->staff()` = staff only).
3. **Model-level default:** add `$attributes = ['is_active' => true]` on `User` so `User::create()->is_active === true` without refresh.
