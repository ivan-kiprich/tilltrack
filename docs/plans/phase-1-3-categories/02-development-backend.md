# Development (backend): Phase 1.3 Categories

## Files created

- app/Models/Category.php
- app/Exceptions/CategoryHierarchyException.php (final, extends DomainException)
- database/migrations/2026_09_30_004943_create_categories_table.php (complete: id, nullable indexed self-FK parent_id restrictOnDelete, name string(100) unique, timestamps; down = dropIfExists)
- database/factories/CategoryFactory.php (unique two-word Latin names; states childOf(Category), root())

## Files modified

None.

## Key decisions

- Guard in `saving` (only when parent_id dirty) throws CategoryHierarchyException; same logic exposed as side-effect-free `parentAssignmentError(?int)`.
- Depth check uses subtree height (moving a subtree is validated).
- `selfAndDescendantIds()` = level-by-level BFS, max 3 queries; `roots()` scope; `level()`, `isRoot()`.
- Name trimmed via mutator; case-insensitive uniqueness NOT enforced at DB level (3.1/3.5 must compare LOWER(name)).
- Deletion guarded by DB FK only.

## Deviations from plan

- Factory name uses `sentence(2, false)` with trailing dot trimmed instead of `words(2, true)` (PHPStan level 7 typing of `words()`).

## Verification

Pint clean, PHPStan 0 errors, full suite passes (62 passed, 3 skipped). Smoke test on SQLite in-memory: self-parent, cycle, depth on create and on move all throw; deleting parent with child -> QueryException; 50 factory rows OK; name trimmed. No test files written, no docs edited, no HTTP surface (no Inertia contract).

## Follow-ups

- Phase 1.4: add Category::products(), products.category_id restrict FK, delete-with-products test.
- Phase 1.8: seeder with firstOrCreate for roots.
- Query-builder writes bypass the guard; concurrent moves not atomic.
- artisan-specialist: verify FK restrict, indexes, rollback.
