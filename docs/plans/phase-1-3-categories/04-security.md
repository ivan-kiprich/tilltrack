# Security Review: Phase 1.3 Categories (nested, max 3 levels)

Scope reviewed (re-read from disk):

- `app/Models/Category.php`
- `app/Exceptions/CategoryHierarchyException.php`
- `database/migrations/2026_09_30_004943_create_categories_table.php`
- `database/factories/CategoryFactory.php`
- `tests/Feature/Models/CategoryTest.php`
- `peck.json`

This phase has no HTTP surface: no routes, controllers, Filament resources, Inertia props, or form requests. Access-control, CSRF and input-validation findings are therefore forward-looking and belong to the phases that add write paths: 2.4 (policies), 3.1 (CategoryResource), 3.5 (import) and 5.2/5.3 (filters).

## Summary

- Critical: 0
- High: 0
- Medium: 1 (documented as a recommendation)
- Out of scope (Low/Info): 7 (2 Low, 5 Info)

No code changes were needed.

## Critical findings (FIXED)

None.

## High findings (FIXED)

None.

## Medium recommendations (NOT FIXED)

### 1. Hierarchy invariants are check-then-write in a model event, so they are not atomic and can be bypassed. See `app/Models/Category.php:52-65` and `:138-167`

**Issue:**
The cycle and depth rules are checked only in the Eloquent `saving` listener.

1. **Race condition.** `Model::save()` does not wrap the event and the write in a transaction or lock. Two concurrent moves can each pass the check against the pre-move tree, then both commit:
    - Moving A under B while B moves under A produces a cycle.
    - Two moves that are each valid alone can together exceed 3 levels.

    This also applies on SQLite: its write lock is taken at the write, not at the `SELECT`s the guard runs.

2. **Bypass paths.** The listener does not run for:
    - `saveQuietly()`, `createQuietly()`, `updateQuietly()`, and `Model::withoutEvents()`
    - query-builder writes: `Category::query()->update([...])`, `insert()`, `upsert()`, and `DB::table('categories')`

    The docblock at `Category.php:50` ("Enforce the tree rules on every Eloquent write path") overstates the guarantee. The development report already notes the bypass and race as follow-ups.

**Exploit / impact:**
This is an integrity issue, not a confidentiality one, and it is only reachable by the Owner (the only role with category write access per Phase 2.4) or by future code that uses a bypass path, such as a bulk `upsert()` in the Phase 3.5 import. A cycle makes its rows unreachable from `roots()`, so they vanish from any tree UI. They also cannot be deleted normally, because each row's `restrictOnDelete` FK blocks the other. An over-depth chain breaks the 3-level UI assumption and makes descendant walks longer (see Low 1).

The walkers themselves are cycle-safe (`$visited` sets in both), so corrupted data cannot cause an infinite loop.

**Recommended fix (Phase 3.1 / 3.5):**

- Run parent changes through one path (an action or service) that holds an exclusive lock while it checks and writes. Options:
    - `Cache::lock('categories:hierarchy')->block(5, fn () => $category->update([...]))`
    - On MySQL/Postgres: `DB::transaction()` with `lockForUpdate()` on the moved row and the target parent chain
    - On SQLite: `BEGIN IMMEDIATE`
- In 3.5, create categories through Eloquent (`firstOrCreate`) or restrict bulk writes to root rows (`parent_id = null`), which cannot violate the rules.
- Optionally add a test in 3.1 asserting that the move path goes through the locked action.
- Reword the `booted()` docblock to "on every evented Eloquent save".

**Why deferred:** This phase has no write surface. The lock belongs with the write path introduced in 3.1, and the fix needs a design decision (lock strategy per DB driver). The listener correctly blocks all single-request invalid writes, which the 23 QA tests cover.

## Out of scope

**Low 1: `subtreeLevels()` has no depth cap (`Category.php:174-202`).**
The walk always terminates, because `$visited` blocks revisits. On valid data it uses at most 3 queries. On corrupted data (a chain deeper than `MAX_DEPTH`, only possible via Medium 1), it runs one `whereIn` query per level, with a frontier up to the whole table. Once Phase 5.2 filters by category plus descendants, a Staff GET request will trigger this walk.

Possible hardening: stop after `MAX_DEPTH + 1` levels. That is still enough to detect over-depth, but it would weaken cycle detection on data that is already corrupt. Not applied: the category table is small and the risk depends on Medium 1.

By contrast, `levelOfId()` (`:207-234`) is bounded at `MAX_DEPTH + 1` lookups (at most 4 queries), is cycle-safe, and fails closed: over-depth returns 4, which the guard rejects.

**Low 2: the guard checks the cast value, but the raw value is written (`Category.php:44-46`, `:59`).**
The guard reads `$category->parent_id`, which the `integer` cast returns as an int. The INSERT/UPDATE, however, sends the raw attribute. For non-canonical input such as `"1.5"`, the guard checks id 1 while the database coerces or rejects `"1.5"` in its own driver-specific way. This is only reachable with unvalidated input.

Phase 3.1 must validate `parent_id` as `nullable|integer|exists:categories,id`. Filament's relationship `Select` already enforces that the option exists.

**Info 1: mass assignment.**
`#[Fillable(['name', 'parent_id'])]` (`Category.php:29`) is an explicit allowlist: `id` and the timestamps are not fillable, and there is no `$guarded = []`. `parent_id` must be fillable for the planned form. Categories are a single global catalogue with no tenant or ownership boundary, so letting the Owner assign any parent does not cross a privilege boundary.

Authorization must come from the Phase 2.4 `CategoryPolicy` (Owner only for create/update/delete) and be enforced in the 3.1 resource. There must be no inline role checks.

**Info 2: exception and error disclosure.**
`CategoryHierarchyException` messages are three static strings plus the `MAX_DEPTH` constant. They contain no ids, names or SQL, so they are safe to show to users.

FK and unique violations raise `QueryException` or `UniqueConstraintViolationException`, whose messages include SQL and bindings. These are only rendered when `APP_DEBUG=true`. In Phase 3.1:

- catch both exception types
- map `CategoryHierarchyException` to a field validation error
- map the delete-with-children FK error to a notification (as already planned for products)

Do not let raw exceptions reach the UI.

**Info 3: output encoding of `name`.**
Names are stored raw; the only change is `mb_trim`. React and Filament escape output by default. Do not render category names with `->html()`, `{!! !!}` or `dangerouslySetInnerHTML` in 3.1, 5.2 or 5.3.

**Info 4: case-insensitive and lookalike uniqueness.**
The DB unique index is exact-match, so `Cables` and `cables` can coexist, as can Unicode lookalikes. This is data quality, not security. 3.1 and 3.5 already plan to compare `LOWER(name)`.

**Info 5: audit logging.**
There is no `LogsActivity` on `Category`. The BA doc explicitly excludes it: categories are not in the Phase 3.2 audit list. Consider logging `parent_id` and `name` changes if category moves become business-relevant.

**Checked and clean:**

- **Injection (A03):** there is no raw SQL in production code. `whereIn`, `whereKey`, `whereNull` and `pluck` all use bindings, and the id comparisons are strict (`===`, `in_array(..., true)`, `(int)` normalisation). The only `DB::statement` is a static `PRAGMA` in the test file, with no input.
- **Data integrity (A08):**
    - The self-FK uses `restrictOnDelete`.
    - When the parent does not exist, the guard allows the write (`:156-158`) and relies on the FK. That FK is enforced, because `config/database.php:42` sets `foreign_key_constraints` to `env('DB_FOREIGN_KEYS', true)`. QA also covers this: "a non-existent parent is rejected by the foreign key".
- **Secrets and configuration (A02/A05):**
    - `.env`, `.env.backup` and `.env.production` are git-ignored.
    - `.env.example` is not changed by this diff (`APP_DEBUG=true` there is the local default).
    - No mail, queue, cache or credential config was touched.
- **Dependencies (A06):** no changes to `composer.json` or `package.json`.
- **SSRF / deserialization (A10/A08):** not applicable.
- **Factory and tests:** test-only code. The factory uses `fake()->unique()`, with no secrets or hardcoded credentials.
- **`peck.json`:** adds the dictionary word "subtree", which has no security relevance.
