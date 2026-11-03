# Development Plan (backend): Phase 1.3 Categories (nested)

Inputs: `_brief.md` (binding DECISIONS 1-3) and `01-business-analysis.md`.
This is a planning pass only. No project source files have been changed.

## 1. Scope after decisions

| BA item                                                        | Status in this phase                                                                                               | Reason                                                               |
| -------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------- |
| FR-1 table `categories` (`id`, `name` string(100), timestamps) | Implement                                                                                                          |                                                                      |
| FR-2 nullable self-FK `parent_id`                              | Implement: FK to `categories.id`, `restrictOnDelete`, indexed                                                      | Decisions 2 and 3                                                    |
| FR-3 name uniqueness                                           | Implement: **global** DB unique index on `name`                                                                    | Decision 1                                                           |
| FR-4 no self-parent, no cycles, depth ≤ 3                      | Implement in the model (`saving` hook), and also expose a side-effect-free check method that 3.1 and 3.5 can reuse | Decision 2 (application layer)                                       |
| FR-5 delete with children refused                              | Implement at DB level only (self-FK `restrictOnDelete`)                                                            | Decision 3                                                           |
| FR-6 `parent()`, `children()`, `isRoot()`, descendant ids      | Implement                                                                                                          | Story 2 and Story 5 contract                                         |
| FR-6 `hasMany(Product::class)`                                 | **Deferred to Phase 1.4**                                                                                          | Brief (1.2 precedent). No PHPStan baseline and no forward reference. |
| FR-7 factory with unique names and a child state               | Implement                                                                                                          |                                                                      |
| `CategorySeeder`                                               | Not in scope (Phase 1.8)                                                                                           |                                                                      |
| Policies, Filament resource, filters, import                   | Not in scope (2.4, 3.1, 3.4, 3.5, 5.x)                                                                             |                                                                      |

**No HTTP surface.** There are no controllers, Form Requests, policies, routes or `Inertia::render` calls in this phase, so there is **no Inertia props contract** and the frontend aspect has nothing to consume here.

Carry-over preferences from Phase 1.2 (approved by the user):

- The backend writes the **complete** migration (columns, self-FK, indexes, SQLite-safe `down()`). The `database` extra phase only verifies it.
- The backend writes **no test files**. Section 7 lists the intended test cases as input for QA.

## 2. Environment facts (verified)

- Laravel 13.33, PHP 8.5, Pest 5.2, Larastan 3.12 at level 7 over `app/`, `database/`, `config/`, `routes/` and `bootstrap/app.php`.
- `Illuminate\Database\Eloquent\Attributes\` provides `Fillable` and `Scope`, among others. `User` uses `#[Fillable]`, a `casts()` method, a class-level `@property` PHPDoc and `/** @use HasFactory<UserFactory> */`, and it is `final` with `declare(strict_types=1)`.
- Tests run on SQLite `:memory:` with `RefreshDatabase` for `tests/Feature` (see `tests/Pest.php`). `config/database.php` sets sqlite `foreign_key_constraints` to `env('DB_FOREIGN_KEYS', true)`, so a self-FK `RESTRICT` fires in tests.
- There is no `app/Exceptions` directory, and AGENTS.md says not to create new base folders without approval (affects Decision D4).
- `.ai/rules` does not exist, so no extra rule files apply.
- There is no `Category` or `Product` model, no categories migration and no related factory, seeder or test.

## 3. Files

### Create

| File                                                                | Purpose                                                                        | How                                                                                                                                                    |
| ------------------------------------------------------------------- | ------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `app/Models/Category.php`                                           | Model with relations, a roots scope, hierarchy helpers and the hierarchy guard | `php artisan make:model Category -mf --no-interaction` (creates the model, migration and factory; all three are then rewritten to project conventions) |
| `database/migrations/2026_09_30_HHMMSS_create_categories_table.php` | Full `categories` schema                                                       | Generated by the command above                                                                                                                         |
| `database/factories/CategoryFactory.php`                            | Unique readable names and a `childOf()` state                                  | Generated by the command above                                                                                                                         |

### Modify

None. `User`, `DatabaseSeeder`, `phpstan.neon`, config and `.env*` are not touched.

## 4. Detailed design

### 4.1 Migration `create_categories_table`

```php
Schema::create('categories', function (Blueprint $table) {
    $table->id();
    $table->foreignId('parent_id')
        ->nullable()
        ->index()
        ->constrained('categories')
        ->restrictOnDelete();
    $table->string('name', 100)->unique();
    $table->timestamps();
});
```

`down()`: `Schema::dropIfExists('categories');`

- `->index()` is explicit because SQLite does not create indexes for FK columns automatically. On MySQL the FK reuses this index, so there is no duplicate. It supports `children()` lookups and descendant walks.
- `restrictOnDelete()` covers Decision 3 (a category with children cannot be deleted). `ON UPDATE` stays at the default. Primary keys never change.
- **SQLite-safe `down()`:** dropping the whole table drops its self-FK and indexes with it. No `dropForeign` or `dropColumn` calls are needed, and SQLite would not support those well. When Phase 1.4 adds `products.category_id`, the rollback order (products first) keeps this valid.
- The file uses `declare(strict_types=1)`, an anonymous class and PHPDoc summaries on `up()`/`down()`, matching `2026_09_30_002429_add_is_active_to_users_table.php`.

### 4.2 Model `App\Models\Category`

Class shape:

- `declare(strict_types=1)`, `final class Category extends Model`
- `#[Fillable(['name', 'parent_id'])]`
- `/** @use HasFactory<CategoryFactory> */ use HasFactory;`
- Class PHPDoc: `@property int $id`, `@property int|null $parent_id`, `@property string $name`, `@property Carbon|null $created_at/$updated_at`, `@property-read Category|null $parent`, `@property-read Collection<int, Category> $children`
- `public const int MAX_DEPTH = 3;` (typed class constant, PHP 8.3+)
- `casts()`: `['parent_id' => 'integer']`. This keeps the strict `===` comparisons in the guard safe on every PDO driver.

Relations and query API:

| Member                                  | Signature                                                 | Behaviour                                                                                                                                                                                                                                                                                      |
| --------------------------------------- | --------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `parent()`                              | `BelongsTo<Category, $this>`                              | `belongsTo(self::class, 'parent_id')`                                                                                                                                                                                                                                                          |
| `children()`                            | `HasMany<Category, $this>`                                | `hasMany(self::class, 'parent_id')`                                                                                                                                                                                                                                                            |
| `roots()`                               | `#[Scope] protected function roots(Builder $query): void` | `whereNull('parent_id')`. Consumers are 1.8, 3.1, 3.5 and 5.3 (root chips).                                                                                                                                                                                                                    |
| `isRoot()`                              | `bool`                                                    | `$this->parent_id === null`                                                                                                                                                                                                                                                                    |
| `level()`                               | `int`                                                     | 1 for a root, 2 for a child, 3 for a grandchild. Walks up with `parent_id` lookups (at most `MAX_DEPTH` queries).                                                                                                                                                                              |
| `selfAndDescendantIds()`                | `list<int>`                                               | Level-by-level BFS: `whereIn('parent_id', $frontier)->pluck('id')`, repeated until the frontier is empty, with a visited set as a safety net. This takes at most 3 queries at depth 3. **Story 5 contract** for 3.4, 5.2 and 5.3: `whereIn('category_id', $category->selfAndDescendantIds())`. |
| `parentAssignmentError(?int $parentId)` | `?string`                                                 | Pure check with no writes. Returns `null` if the model may take `$parentId` as its parent, otherwise a human-readable reason. 3.1 can wrap it in a closure validation rule, and 3.5 can call it before saving.                                                                                 |

`parentAssignmentError()` algorithm (the checks run in this order):

1. `$parentId === null` → `null` (becoming or staying a root is always allowed; Story 3 "move B to root").
2. `$this->exists` and `$parentId === $this->id` → "A category cannot be its own parent."
3. `$this->exists` and `$parentId` is in `selfAndDescendantIds()` → "A category cannot be moved under one of its own sub-categories." (indirect cycle, E-1)
4. `$parentLevel = static::levelOfId($parentId)`. If the parent row does not exist, return `null` and let the FK reject the insert (E-10, Story 3).
5. `$subtreeHeight` is 1 for a new model. For an existing model it is the number of BFS levels in its subtree (the same walk as `selfAndDescendantIds()`, sharing a private helper that returns the levels). If `$parentLevel + $subtreeHeight > MAX_DEPTH`, return "Categories can be nested at most 3 levels deep." This covers moving a subtree (E-2).

Private helper `levelOfId(int $id): ?int` walks `parent_id` upward with `static::query()->whereKey($id)->value('parent_id')`. It keeps a visited set and stops after `MAX_DEPTH + 1` steps so corrupted data can never cause an infinite loop, and it returns `null` if the starting row is missing. `level()` delegates to it, using its own `parent_id` so it saves one query.

Guard wiring (all Eloquent write paths):

```php
protected static function booted(): void
{
    static::saving(function (Category $category): void {
        if (! $category->isDirty('parent_id')) {
            return;
        }
        $error = $category->parentAssignmentError($category->parent_id);
        if ($error !== null) {
            throw new DomainException($error);
        }
    });
}
```

- `isDirty('parent_id')` is true on create whenever `parent_id` is set, and false on renames, so renames cost no queries.
- Because the exception is thrown in `saving`, nothing is persisted and the in-memory model keeps the rejected value. The tests check the DB state with `fresh()`.

Name normalisation (E-4, partial): a `name()` accessor/mutator `Attribute::make(set: fn (string $value): string => trim($value))`, so every write path stores trimmed names. **Case-insensitive uniqueness is not enforced at DB level** (SQLite is case-sensitive, MySQL `_ci` is not). 3.1 validation and 3.5 import must compare with `LOWER(name)`. This is recorded as a follow-up.

Deletion: there is no model-level `deleting` hook. The self-FK `RESTRICT` is the guard (Decision 3). 3.1 will pre-check `children()->exists()` (and `products()->exists()` from 1.4) to show a friendly message.

### 4.3 Factory `Database\Factories\CategoryFactory`

- `final`, `@extends Factory<Category>`
- `definition()`: `['name' => Str::title(fake()->unique()->words(2, true)), 'parent_id' => null]`. It uses two Latin lorem words (for example "Voluptas Aut"), so:
    - the unique pool is large enough for any realistic `count(N)` (a single `word()` has about 180 entries, and that runs out quickly), and
    - names can never collide with the 1.8 seeder's English names such as "Chargers" (E-7).
    - The Faker `unique()` state is per container, so it resets for every test.
- States, each with a one-line PHPDoc summary in the existing "Indicate that ..." style:
    - `childOf(Category $parent): static` sets `parent_id` to `$parent->id` (FR-7).
    - `root(): static` sets `parent_id` to `null`. This is explicit and readable in tests.
- `Category::factory()->for($parent, 'parent')` also works out of the box because of the `parent()` relation.

## 5. Implementation order

1. `php artisan make:model Category -mf --no-interaction`
2. Migration (section 4.1). It comes first because the model behaviour depends on the FK and the unique index.
3. Model (section 4.2): relations, scope, `isRoot`, `level`, `selfAndDescendantIds`, `parentAssignmentError`, the `booted()` guard and the name mutator.
4. Factory (section 4.3).
5. Verify:
    - `vendor/bin/pint --dirty --format agent`
    - `vendor/bin/phpstan analyse` (level 7 has to pass on the generic relation PHPDoc and on the `pluck`/`value` return types, which are cast to `int` explicitly)
    - `php artisan migrate:fresh` against a scratch SQLite file, followed by `migrate:rollback`
    - a quick tinker smoke test of the guard, deleted afterwards (there are no tests in this phase)
    - the existing suite `php artisan test --compact` for non-regression

## 6. Design decisions

- **D1: adjacency list with no package** (Decision 2). The BFS takes at most 3 queries at depth 3 and the table is tiny. No recursive CTE is used, so behaviour is identical on SQLite and MySQL.
- **D2: the guard lives in the model's `saving` event**, so it covers Filament, import, seeder, tinker and direct `save()`/`update()` calls (FR-4, G-1). The same logic is exposed as the pure `parentAssignmentError()`, so 3.1 and 3.5 can validate before saving and show friendly messages instead of catching exceptions.
- **D3: the depth check uses the subtree height, not just the moved node** (E-2). Moving B (with child C) under a level-2 node is rejected because C would end up at level 4.
- **D4: SPL `DomainException` instead of a custom exception class.** A custom `App\Exceptions\CategoryHierarchyException` would need a new `app/Exceptions` base folder, which AGENTS.md says requires approval. If the user prefers a dedicated class, only the `throw` line changes. **Open for confirmation.**
- **D5: DB-level integrity where the DB can enforce it:** a global unique `name`, a self-FK that rejects missing parents, and `RESTRICT` on delete. The application layer only covers what the DB cannot (cycles and depth).
- **D6: `products()` is deferred to 1.4.** Phase 1.4 must add `Category::products(): HasMany<Product, $this>` and the "delete category with products throws" test.

## 7. Intended test cases (input for QA, not written by backend)

Suggested file: `tests/Feature/Models/CategoryTest.php` (the 1.2 precedent). Schema checks can live there too or in `tests/Feature/Database/SchemaTest.php`.

Schema and constraints:

1. `categories` has the columns `id`, `parent_id` (nullable), `name` and `created_at`/`updated_at`. `Schema::getIndexes('categories')` shows a unique index on `name` and an index on `parent_id`. `Schema::getForeignKeys('categories')` shows `parent_id → categories.id`, on delete `restrict`.
2. A duplicate `name` throws `UniqueConstraintViolationException`, both at root level and when the second row is a child of another category (global uniqueness).
3. A non-existent `parent_id` throws `QueryException` (FK).
4. Deleting a parent that has a child throws `QueryException`, and both rows remain.
5. Deleting a leaf succeeds.

Relations and helpers:

6. `childOf($root)`: `parent` is `$root`, `$root->children` contains the child, `$root->isRoot()` is true and `$child->isRoot()` is false.
7. `Category::roots()` returns only categories with a null `parent_id`.
8. `level()` returns 1, 2 and 3 for root, child and grandchild.
9. `selfAndDescendantIds()` on the root of a three-level tree with siblings returns exactly the ids of the whole subtree (order-insensitive), and a leaf returns `[own id]`.

Hierarchy guard (FR-4):

10. Self-parent: `$a->update(['parent_id' => $a->id])` throws `DomainException`, and `$a->fresh()->parent_id` is null.
11. Indirect cycle: with A → B → C, setting A's parent to C throws, and the tree is unchanged.
12. Depth on create: creating a child under a level-3 node throws, and the row count is unchanged.
13. Depth on move (E-2): with a root R1 → X (level 2) and a separate root B → C, moving B under X throws because C would be at level 4. Moving B under R1 succeeds because C ends up at level 3.
14. Moving a child to root (`parent_id => null`) succeeds.
15. A rename that does not change `parent_id` succeeds and triggers no hierarchy check.
16. `parentAssignmentError()` returns `null` for a valid parent and a string for each invalid case (dataset), and writes nothing to the DB.

Factory and normalisation:

17. `Category::factory()->count(50)->create()` creates 50 distinct names without errors.
18. A name of `'  Cables  '` is stored as `'Cables'`.

## 8. Risks and edge cases

- **R1: the guard can be bypassed by query-builder writes** (`Category::query()->update([...])` and `DB::table()`), because those skip model events. No current or planned code does this. Later phases should be told to use model `save()`/`update()` for `parent_id`.
- **R2: concurrent moves.** Two simultaneous re-parents could together form a cycle or exceed the depth limit, because the check and the write are not atomic. The risk is acceptable for a single-Owner shop with tens of categories. A `lockForUpdate` transaction could be added later if needed.
- **R3: case sensitivity (E-4).** "Cables" and "cables" are distinct on SQLite and duplicates on MySQL `_ci`. Names are trimmed in the model, but 3.1 and 3.5 must validate case-insensitively.
- **R4: `restrictOnDelete` on SQLite** only works while `foreign_keys` is enabled. That is the default here (`DB_FOREIGN_KEYS` defaults to true), but it must not be turned off in `.env`.
- **R5: the phases doc has not been updated for nesting (BA C-3).** Phases 3.1, 3.4, 3.5, 5.2 and 5.3 must use `selfAndDescendantIds()`, `roots()` and `parentAssignmentError()`. The orchestrator or user should update `docs/project-phases.md`, which is outside the backend scope.
- **R6: Larastan types.** `pluck()`/`value()` return `mixed` elements. Map them explicitly to `int` so the `list<int>` return types stay truthful at level 7.

## 9. Convention skills to invoke during implementation

- `laravel:eloquent-patterns`: relations with generics, `#[Scope]`, model events, `Attribute` mutators
- `laravel:laravel-conventions`: `make:model -mf`, migration style, factory states
- `php-foundation:php-conventions`: strict types, `final`, typed constants, PHPDoc array shapes and `list<int>`
- `php-foundation:composer-tooling`: Pint and PHPStan runs
- `php-foundation:php-testing`: only to shape the QA test list in section 7 (no tests are written by backend)

## 10. Follow-ups

- **For artisan-specialist (verification only):** confirm the self-FK is `RESTRICT` and the `parent_id` and `name` indexes exist on SQLite, that `migrate:rollback` drops the table cleanly, and that deleting a parent with a child fails at DB level.
- **Phase 1.4:** add `Category::products()`, the `products.category_id` FK with restrict, and the "delete category with products throws" test.
- **Phase 1.8:** `CategorySeeder` should use `Category::firstOrCreate(['name' => ...])` for its 7 roots.

---

## Approval amendments (user-approved at the plan gate; these OVERRIDE the plan above)

1. **Custom exception:** create `app/Exceptions/CategoryHierarchyException.php` (final, extends `\DomainException`; the new `app/Exceptions` folder is approved). The hierarchy guard throws it instead of a bare `DomainException`. `parentAssignmentError()` stays as the side-effect-free check.
2. **Phases doc:** the documentation phase (not development) updates `docs/project-phases.md` for nesting. Development must not edit docs.
3. Otherwise approved as written: complete migration by backend, no test files in development.
