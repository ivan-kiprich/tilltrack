# Database Phase: Phase 1.7 – Settings Storage

> Written by the orchestrator from the artisan-specialist report. The agent's instructions forbid it from writing report files.

## Summary

The agent changed no files: both migrations were already correct. It made no factory or seeder changes.

- **Migrations:**
    - `database/migrations/2022_12_14_083707_create_settings_table.php`
    - `database/settings/2026_10_27_185105_create_shop_settings.php`
- **Migration run:** success.
- **Rollback test:** success.

## Verification

`database.default` is `mysql`. All fresh-schema checks used a throwaway SQLite file in the scratchpad, so the dev MySQL database was not touched.

| Check                       | Result                                                                                                                        |
| --------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| Fresh `migrate`             | All 17 migrations applied                                                                                                     |
| `settings` table            | `group` and `name` NOT NULL, `locked` default 0, `payload` NOT NULL, timestamps                                               |
| Unique index                | `settings_group_name_unique` (`group`, `name`)                                                                                |
| `shop.*` rows               | 4: `shop_name="Laravel"` (from `app.name`), `currency="USD"`, `timezone="UTC"` (from `app.timezone`), `low_stock_threshold=5` |
| Second `migrate`            | "Nothing to migrate" (no-op)                                                                                                  |
| `migrate:rollback --step=1` | Reverted only the shop settings migration, leaving 0 shop rows                                                                |
| Re-migrate                  | Restored the 4 rows                                                                                                           |

## Notes

- `artisan migrate` has not run on the dev MySQL database. Run it before using the app: `php artisan migrate`.
- The `shop_name` and `timezone` defaults come from `app.name` and `app.timezone` when the migration runs in each environment.
- Commands are listed in `_commands.log`.
