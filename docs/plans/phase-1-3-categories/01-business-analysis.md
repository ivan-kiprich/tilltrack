# Business Analysis: Phase 1.3 Categories (with nesting)

## Executive summary

We are adding the `categories` table, the `Category` model and its factory. Products (Phase 1.4), the seeder (1.8), the Filament resource (3.1), the product filters (3.4, 5.2, 5.3) and the import (3.5) all depend on it. The user added a requirement that is not in the phases doc: **categories can be nested**. This turns a flat lookup table into a self-referencing hierarchy, so the parent reference, uniqueness, depth, cycles, deletion and the meaning of "products in a category" all have to be decided. This phase covers the database layer only (migration, model, factory, schema tests). The UI, filters and import behaviour belong to later phases, but the decisions made here constrain them.

Note: the `grill-me` interview step was not run because no skill invocation tool is available in this subagent context. The open questions below replace it and should go to the user.

## Sources

| ID  | Source                                                                                                                                                                                        |
| --- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| S1  | `docs/plans/phase-1-3-categories/_brief.md` (includes the user addition "Category can be nested")                                                                                             |
| S2  | `docs/project-phases.md` lines 81-90 (Phase 1.3)                                                                                                                                              |
| S3  | `docs/project-phases.md` lines 41-51 (Phase 1 general conventions), 92-115 (1.4 Products), 224-241 (1.8 seeders and Phase 1 tests)                                                            |
| S4  | `docs/project-phases.md` 3.1 (CategoryResource), 3.4 (category filter), 3.5 (import creates missing categories), 5.2/5.3 (category filter and chips)                                          |
| S5  | `docs/user-stories.md` US-2.1 (lines 110-121), US-2.2 (line 133: "selected from managed list"), US-2.5/2.6 (filter by category), US-2.7 (line 224: missing categories auto-created)           |
| S6  | `AGENTS.md` (no new dependencies without approval, make:model, Pest, Pint, factories)                                                                                                         |
| S7  | Phase 1.2 precedent: `docs/plans/phase-1-2-users-extension/02-development-plan-backend.md` Decision 1 (relations to models that do not exist yet are deferred to the phase that creates them) |
| S8  | Codebase scan (see "Codebase context")                                                                                                                                                        |

## Functional requirements

| #    | Requirement                                                                                                                                                                                                                                                                                         | Source                                                  | Codebase status                                 |
| ---- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------- | ----------------------------------------------- |
| FR-1 | Table `categories` has `id`, `name` string(100) and timestamps.                                                                                                                                                                                                                                     | S2                                                      | New. No migration exists.                       |
| FR-2 | **Nesting:** each category has an optional parent category. Root categories have no parent, and a category can have many children. Referential integrity is enforced by a self-referencing foreign key.                                                                                             | S1 (user addition)                                      | New. Not in S2, so it extends the phases doc.   |
| FR-3 | **Name uniqueness.** S2/S5 say the name is unique. Nesting raises the question of whether uniqueness is global or per sibling group (OQ-1). The recommendation is to keep it **global** and enforce it with a DB unique index.                                                                      | S2, S5 US-2.1, S1                                       | Conflict C-1                                    |
| FR-4 | **Hierarchy integrity:** a category cannot be its own parent or the parent of any of its ancestors (no cycles), and depth must not exceed the agreed limit (OQ-2). These rules must hold for **every write path** (Filament form, import, seeder, direct model saves), not only the Phase 3.1 form. | S1 (implied by nesting)                                 | Gap G-1. The DB cannot enforce cycles or depth. |
| FR-5 | **Deletion with children:** deleting a category that still has child categories is refused (recommended: restrict at the DB level, mirroring the products FK rule). See OQ-3.                                                                                                                       | S1, by analogy with S3 (`restrictOnDelete` on products) | Gap G-2                                         |
| FR-6 | Model `Category` exposes the hierarchy (parent, children, and a way to tell whether it is a root). `hasMany(Product::class)` is **deferred to Phase 1.4**, following the 1.2 precedent.                                                                                                             | S2, S7                                                  | `App\Models\Product` does not exist. See C-2.   |
| FR-7 | `CategoryFactory` produces unique, human-readable names (e.g. "Chargers", "Cables") and can create a child of a given category.                                                                                                                                                                     | S2, S1                                                  | New                                             |

Out of scope for 1.3: Filament UI (3.1), filters (3.4, 5.2, 5.3), import behaviour (3.5), `CategorySeeder` (1.8), policies (2.4) and activity logging. Categories are not in the audit list in 3.2.

## Non-functional requirements

- **Performance:** The table is tiny (the seeder has 7 roots, and a shop will realistically have tens of categories). Hierarchy reads, including "all descendants of X" for filters and counts, can load the whole table cheaply. No nested-set or closure-table structure is justified at this scale. Index `parent_id` because the FK needs it and children lookups use it.
- **Dependencies:** **No new package** (S6). An adjacency-list model (`parent_id`) needs nothing beyond Eloquent. Packages such as `staudenmeir/laravel-adjacency-list` (recursive CTEs) or `kalnoy/nestedset` would need approval, and at this data size they add migration and maintenance complexity with no measurable benefit. Recursive CTEs are available on both target engines (SQLite for dev/tests, MySQL 8 for production) if they are ever needed.
- **Portability:** The behaviour must be identical on SQLite (tests, `phpunit.xml`, in-memory, FKs enabled by default in `config/database.php`) and MySQL (production per the Architecture Decisions). Two engine differences matter here: unique indexes with NULLs, and case sensitivity of `name`. See E-3 and E-4.
- **Security:** No HTTP surface in this phase. Later, Owner-only access to categories is enforced in 2.4 and 3.1 (US-1.4: Staff cannot access categories).
- **Static analysis:** PHPStan (Larastan) level 7 covers `app/` and `database/`. The self-relations need generic PHPDoc (`BelongsTo<Category, $this>`, `HasMany<Category, $this>`) plus `@property` docblocks for `parent_id` and `name`, as done in `App\Models\User`.
- **Conventions:** `declare(strict_types=1)`, `final` classes, attribute-style `#[Fillable]` (see `User`), explicit return types, PHPDoc summaries on factory states, `php artisan make:model Category -mf --no-interaction`, and Pint on dirty files.

## User stories (Gherkin)

### Story 1: Flat category list (baseline per the phases doc)

**As an** Owner
**I want** a controlled list of uniquely named categories
**So that** products are grouped consistently for search and reporting (US-2.1)

**Acceptance criteria:**

- Given the migrations have run, When I inspect `categories`, Then it has `id`, `name` (string 100, not null), a nullable `parent_id`, and timestamps.
- Given a category "Cables" exists, When another category named "Cables" is inserted (anywhere in the tree, if OQ-1 = global), Then the DB rejects it with a unique-constraint violation.
- Given `Category::factory()->count(10)->create()`, Then 10 categories exist with distinct names and no errors.

### Story 2: Nest a category under a parent

**As an** Owner
**I want** to place a category under another category (e.g. "Wireless Chargers" under "Chargers")
**So that** related product groups are organised hierarchically

**Acceptance criteria:**

- Given a root "Chargers", When I create "Wireless Chargers" with "Chargers" as its parent, Then `parent` returns "Chargers" and "Chargers"'s `children` contains "Wireless Chargers".
- Given a category with no parent, Then it is identified as a root.
- Given a factory call that creates a child of a given category, Then the child's `parent_id` equals that category's id.
- Given a parent at the maximum allowed depth (OQ-2), When I try to add a child to it, Then the save is rejected and nothing is persisted.

### Story 3: The hierarchy never contains a cycle

**As an** Owner
**I want** the system to prevent impossible hierarchies
**So that** category trees, filters and counts never loop or break

**Acceptance criteria:**

- Given category A, When I set A's parent to A, Then the change is rejected and A is unchanged.
- Given A → B → C (A is the root), When I set A's parent to C, Then the change is rejected and the tree is unchanged.
- Given A → B, When I move B to become a root (parent cleared), Then it succeeds.
- Given a parent id that does not exist, When I save, Then the FK rejects it.

### Story 4: Deleting a category with children is guarded

**As an** Owner
**I want** a category that still has sub-categories to be protected from deletion
**So that** no category is silently orphaned or deleted along with its subtree (and, from Phase 1.4, no products lose their category)

**Acceptance criteria:**

- Given "Chargers" has child "Wireless Chargers", When "Chargers" is deleted at the DB level, Then a query exception is thrown and both rows remain (if OQ-3 = restrict).
- Given a leaf category with no products, When it is deleted, Then it is removed.
- Phase 1.4 and later: Given a category with products, When it is deleted, Then the FK restrict throws (Phase 1 test list, S3). **This test can only be written in Phase 1.4.**

### Story 5: Products in a parent category (contract for later phases)

**As an** Owner or Staff member filtering products
**I want** filtering by a parent category to include the products of its sub-categories
**So that** choosing "Chargers" also shows "Wireless Chargers" products (US-2.5, US-2.6, US-4.1)

**Acceptance criteria (verified in 3.4, 5.2 and 5.3, not in 1.3):**

- Given "Chargers" (2 direct products) → "Wireless Chargers" (3 products), When filtering by "Chargers", Then 5 products are returned (if OQ-3 = include descendants).
- Given the same data, When the Phase 3.1 list shows counts, Then the displayed count semantics match the decision (direct and/or total, OQ-3).
- 1.3 deliverable: the model provides a way to get a category's own id plus all descendant ids, and it works up to the maximum depth.

## Data model sketch

- **categories** (new)
    - `id` (PK)
    - `parent_id`: nullable FK → `categories.id`, indexed, on delete **restrict** (recommended; alternatives in OQ-3)
    - `name`: string(100), not null, **unique** (global, recommended OQ-1) _or_ unique per (`parent_id`, `name`) (alternative, see E-3)
    - `created_at`, `updated_at`
    - Not included (not requested): `slug`, `position`/sort order, `depth` column, soft deletes, description
- **Relationships**
    - Category 0..1 → parent Category (`parent`)
    - Category 1 → * child Categories (`children`)
    - Category 1 → * Product (`products`), **added in Phase 1.4** alongside `products.category_id` (restrictOnDelete, S3)
- **Invariants (application-enforced):** no self-parenting, no cycles, depth ≤ agreed maximum. Also (OQ-3) whether products may be attached to non-leaf categories. The recommendation is yes, which requires no rule.

## API contract sketch

No HTTP endpoints in this phase. Contracts consumed by later phases:

- **1.4 Products:** `products.category_id` → `categories.id` restrictOnDelete; `Category::products()` HasMany; `Product::category()` BelongsTo.
- **1.8 CategorySeeder:** 7 root categories, idempotent by `name` (works directly with global uniqueness).
- **3.1 CategoryResource:** list with product counts (semantics per OQ-3); create/edit with a parent select that excludes self and descendants; name uniqueness validation; delete guard for products **and** children.
- **3.4 / 5.2 / 5.3 filters:** category filter (including descendants per OQ-3). The `?category=` query param in 5.2 stays a single id.
- **3.5 Import:** the CSV has one "category" column (a name). With global uniqueness it resolves to exactly one category; a missing name is created as a **root**.

## Codebase context (for the dev phase)

| Area              | Location                                                                                                           | Notes                                                                                                                                                                                                                                                                  |
| ----------------- | ------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Model pattern     | `app/Models/User.php`                                                                                              | `final`, `declare(strict_types=1)`, `#[Fillable([...])]` attribute, `casts()` method, class-level `@property` PHPDoc, `/** @use HasFactory<...> */`                                                                                                                    |
| Factory pattern   | `database/factories/UserFactory.php`                                                                               | `final`, `@extends Factory<Model>`, states with a one-line PHPDoc summary                                                                                                                                                                                              |
| Migration pattern | `database/migrations/2026_09_30_002429_add_is_active_to_users_table.php`                                           | `declare(strict_types=1)`, anonymous class, reversible `down()`                                                                                                                                                                                                        |
| Test pattern      | `tests/Feature/Models/UserTest.php`                                                                                | Pest `test()` style, `expect()` chains, datasets. Model tests live in `tests/Feature/Models/` (the phases doc names `tests/Feature/Database/SchemaTest.php`; the 1.2 precedent used `tests/Feature/Models/`). Feature tests use `RefreshDatabase` on SQLite in-memory. |
| DB engines        | `phpunit.xml` (sqlite `:memory:`), `.env.example` (`DB_CONNECTION=sqlite`), Architecture Decisions (MySQL in prod) | `config/database.php` has sqlite `foreign_key_constraints` true by default, so FK restrict is testable in SQLite                                                                                                                                                       |
| Static analysis   | `phpstan.neon` level 7, paths `app/` + `database/`                                                                 | Generic relation PHPDoc is required                                                                                                                                                                                                                                    |
| Rules dir         | `.ai/rules`                                                                                                        | Does not exist, so no extra rules apply                                                                                                                                                                                                                                |
| Dependencies      | `composer.json`                                                                                                    | No tree/nested-set package installed. Filament 4 has no built-in tree resource (only a concern for 3.1).                                                                                                                                                               |
| Existing code     | none                                                                                                               | No `Category` model, migration, factory, seeder or test exists, so nothing is duplicated                                                                                                                                                                               |

## Conflicts and gaps

- **C-1 (source conflict): uniqueness vs nesting.** S2 and US-2.1 say the name is unique (globally). Nesting often implies sibling-scoped names (e.g. "Accessories" under both "Chargers" and "Cables"). Global uniqueness keeps S2, US-2.1, the 1.8 seeder and the 3.5 import (which matches by name) unambiguous. Sibling scoping breaks import matching and needs a path syntax or a disambiguation rule. See OQ-1.
- **C-2 (dependency): `hasMany(Product::class)`** references a model from Phase 1.4. Following precedent S7, defer it to 1.4. The Phase 1 test "Deleting a category that has products throws" also moves to 1.4.
- **C-3 (scope extension): nesting is not in the phases doc.** It adds hierarchy concerns to 3.1 (parent select, children guard, count semantics), 3.4/5.2/5.3 (descendant-aware filters, chip UI for a tree) and 3.5 (where new categories go). `docs/project-phases.md` should be updated so those phases pick it up. Otherwise they will be implemented flat.
- **G-1: cycle and depth rules cannot be enforced by the DB** (no triggers in scope). The rule must live in the domain layer and cover all write paths (FR-4), not only Filament validation.
- **G-2: self-FK on-delete behaviour is unspecified.** Options: restrict (recommended), cascade (deletes the subtree and, from 1.4, fails anyway if any descendant has products), or set null (silently promotes children to roots).
- **G-3: count semantics** for the 3.1 "products count" column and the filters (direct vs including descendants) are unspecified.

## Edge cases & error scenarios

- E-1: Self-parent (A.parent = A) and indirect cycles (A → B → C → A) must be rejected (Story 3).
- E-2: Moving a subtree: re-parenting B (with children) under another node must respect the max depth for B's **deepest descendant**, not only B.
- E-3: **NULL in composite unique (if sibling-unique is chosen):** in both MySQL and SQLite, `UNIQUE(parent_id, name)` treats NULLs as distinct, so two root categories named "Cables" would be allowed. The DB alone would not enforce root-level uniqueness. Global uniqueness avoids this.
- E-4: **Case sensitivity:** MySQL's default `utf8mb4_*_ci` collation treats "Cables" and "cables" as duplicates, but SQLite's default does not. Tests (SQLite) and production (MySQL) will disagree unless the Phase 3.1 validation and 3.5 import compare case-insensitively. Surrounding whitespace should be trimmed.
- E-5: Name length: 100 characters max; the import may supply longer names (3.5 row validation).
- E-6: Deleting a parent that has children → restricted (OQ-3). Deleting a leaf that has products → restricted by the 1.4 FK.
- E-7: Factory name collisions: the random factory words can collide with seeder names ("Chargers") in tests that run `CategorySeeder` and also use the factory. The unique index would throw. Faker's unique pool is also finite across large `count()` calls.
- E-8: Concurrent creation of the same name (two Owners, or the import running during manual creation): the unique index is the final guard, and the import's find-or-create must tolerate the race (3.5 concern).
- E-9: Moving a category with products to a new parent changes which parent filters include those products. This is expected behaviour, but the Owner may be surprised by it (3.1 UX).
- E-10: A non-existent `parent_id` → FK violation.
- E-11: Products on non-leaf categories (e.g. a product directly in "Chargers" while "Wireless Chargers" exists) are allowed unless OQ-3 says leaf-only.

## Verifiable acceptance criteria (tied to FRs)

1. FR-1/FR-2: `categories` has `id`, `name` (not null), nullable `parent_id` with a FK to `categories.id` and an index, and timestamps. `migrate:rollback` drops the table cleanly.
2. FR-3: Inserting a duplicate `name` throws a unique-constraint `QueryException` (anywhere in the tree if global; within the same parent if sibling-scoped).
3. FR-2/FR-6: `parent` / `children` relations return the correct models, and a root reports no parent.
4. FR-4: Self-parenting and indirect cycles are rejected on save, and the tree is unchanged afterwards.
5. FR-4: Exceeding the max depth, including by moving a subtree, is rejected.
6. FR-5: Deleting a category with children throws (restrict) and both rows remain. Deleting an empty leaf succeeds.
7. FR-6: The model can return its own id plus all descendant ids (the contract for Story 5), and it is correct at the maximum depth.
8. FR-7: `Category::factory()->count(N)->create()` gives N distinct names. The child state sets `parent_id`.
9. C-2: No `products()` relation or product-FK test in 1.3. Both are added in 1.4.
10. Non-regression: the existing suites stay green, and `vendor/bin/pint --dirty --format agent` and PHPStan level 7 pass.

## Risks & dependencies

- **Scope creep in later phases (C-3):** 3.1, 3.4, 3.5, 5.2 and 5.3 each grow a hierarchy aspect. If the phases doc is not updated, those phases will be built flat and will conflict with this schema.
- **Filament 3.1 UI:** Filament 4 has no native tree view. A tree plugin needs approval. An indented or "Parent › Child" label in a normal table and select is achievable without one.
- **Mobile category chips (5.3):** a tree does not fit a flat chip row on a 360 px screen. 5.3 needs a UX decision (roots only, or a two-step selection).
- **Engine divergence (E-3, E-4)** between SQLite tests and MySQL production.
- **Dependency:** Phase 1.4 for the products relation and FK test.

## Open questions for stakeholders

1. **Name uniqueness: global or among siblings?**
    - (a) **Global unique (recommended).** Matches S2 and US-2.1 as written, is enforced by a single DB index, keeps the 1.8 seeder idempotent by name, and keeps the 3.5 import's single "category" column unambiguous.
    - (b) Unique among siblings. Allows "Accessories" under several parents, but needs E-3 handling for roots and a path syntax for import (e.g. "Chargers > Wireless"). It also makes filter chips ambiguous.
2. **Depth and structure: how deep can nesting go, and do we use a package?**
    - (a) **Fixed maximum of 3 levels (recommended), with a plain `parent_id` adjacency list and no package.** The table is tiny, so descendant lookups can load it in memory, and a depth limit keeps the 3.1 selects and the 5.3 mobile chips usable.
    - (b) Two levels only (root → child). This is the simplest option (descendants = direct children) but may be too rigid.
    - (c) Unlimited depth. Needs recursive queries; a package (`staudenmeir/laravel-adjacency-list`) would require approval. Not warranted at this scale.
3. **Products and deletion semantics in a tree:**
    - (a) **Recommended:** filtering by a category includes its descendants' products. The 3.1 list shows the total count (including descendants), optionally alongside the direct count. Products may be assigned to any level, not only leaves. Deleting a category with children is **restricted** (self-FK `restrictOnDelete`, clear message in 3.1), consistent with the products rule. Categories created by the import are roots.
    - (b) Alternatives: direct-only filters and counts; leaf-only product assignment; cascade-delete the subtree, or promote children to root (`nullOnDelete`) when a parent is deleted.

## Estimated complexity

**small-to-medium** for Phase 1.3 itself: one migration with a self-FK, a model with relations and a hierarchy-integrity guard (cycle and depth), a factory with a child state, and one feature test file. The cycle/depth invariant is the only non-trivial part. The downstream impact on 3.1, 3.4, 3.5, 5.2 and 5.3 is **medium**, and those phases should be re-scoped (C-3).
