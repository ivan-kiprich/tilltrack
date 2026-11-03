# Phase 3/6: database — verification report (artisan-specialist)

Written by the orchestrator from the agent's compact report (the agent returned findings inline only).

**Result:** verification passed. No changes were made; none were needed.

Everything ran against a throwaway SQLite file in the session scratchpad (`DB_CONNECTION=sqlite`). The project dev DB was not touched.

## Migration `2026_09_30_002429_add_is_active_to_users_table.php`

- **Pre-existing row:** a user row inserted before the migration read `is_active = 1` (true) afterwards.
- **Column:** `tinyint(1)`, NOT NULL, default `'1'`. A separate index exists on `is_active`.
- **Rollback:** `migrate:rollback --step=1` succeeded, and `Schema::hasColumn('users','is_active')` returned false. The index drop and column drop in `down()` work on SQLite.
- **Re-migrate:** `migrate` applied cleanly again.
- **Migration file:** the file was restored to `database/migrations/`, and `git status` matches the starting state.

## UserFactory states (role and `is_active` read back from the DB)

| State                 | `is_active` | Roles                                              |
| --------------------- | ----------- | -------------------------------------------------- |
| plain                 | true        | none                                               |
| `owner()`             | true        | owner                                              |
| `staff()`             | true        | staff                                              |
| `inactive()`          | false       | none                                               |
| `owner()->inactive()` | false       | owner                                              |
| `staff()->inactive()` | false       | staff                                              |
| `staff()->owner()`    | true        | owner only (`syncRoles` replaces the earlier role) |

The `owner()` and `staff()` states create the role row if it is missing (`findOrCreate`), so no seeder is needed.

## Notes for QA

- The Xdebug "could not connect" warnings in the output are harmless.
- `DatabaseSeeder` and `RoleSeeder` were not touched, and nothing was committed.
