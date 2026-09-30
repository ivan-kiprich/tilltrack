# Database Phase: Categories (Phase 1.3)

Verified on a throwaway SQLite file in the session scratchpad (deleted afterwards). No files changed.

- migrate: success. Columns id, parent_id (nullable int), name varchar(100), timestamps.
- parent_id self-FK: restrict on delete. Indexes: categories_parent_id_index, categories_name_unique.
- Deleting a parent that has a child fails with an FK violation. Duplicate name insert is blocked.
- Factory: default, root(), childOf() and count(50) all create valid records.
- rollback --step=1 on an empty table: success. Re-migrate: success.
- Note: on SQLite, rollback fails while the table still holds parent/child rows (drop table trips the FK check). This is SQLite-specific. Tests use RefreshDatabase, so it does not affect them.
