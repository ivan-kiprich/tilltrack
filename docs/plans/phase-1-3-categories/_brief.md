# Brief

Implement **Phase 1.3: Categories** from `docs/project-phases.md` (lines 81-90).

Original request: "read phase 1.3 from @docs/project-phases.md and work on it. Category can be nested"

Scope per the phases doc:

- Table `categories`: `id`, `name` string(100) unique, timestamps.
- Model `Category`: `hasMany(Product::class)`. The factory produces unique words (e.g. Chargers, Cables).

**User addition (not in the phases doc): categories can be nested** (parent/child hierarchy). This changes the schema and uniqueness rules, so business analysis must resolve how.

Context:

- Phase 1.2 (Users) is merged into main.
- The `Product` model does not exist yet (Phase 1.4). The Phase 1.2 precedent: relations to models that don't exist yet were deferred to the phase that creates the model.
- Consumers: Phase 1.4 products `category_id` restrictOnDelete; 1.8 CategorySeeder (Chargers, Cables, Covers, Earphones, Screen Protectors, Power Banks, Accessories); 3.1 CategoryResource (list with product counts, unique name, delete guard); 3.4 category filter; 3.5 import creates missing categories; 5.2/5.3 category filter and chips.
- Phase 1 test list: "Deleting a category that has products throws (FK restrict)".

## Decisions (user, after business analysis) — binding

1. **Names are globally unique** across the whole tree (DB unique index on `name`, as in the phases doc).
2. **Max depth: 3 levels**, using a self-referencing nullable `parent_id` (adjacency list). No new package. Depth and cycle checks are enforced in the application layer (model), since the DB cannot enforce them.
3. **Tree rules:** filtering by a category includes its descendants' products; products may sit at any level; deleting a category that has children is refused (restrict); import (Phase 3.5) creates root categories.

Carried over from the Phase 1.2 precedent (BA recommendation): `hasMany(Product::class)` and the "deleting a category with products throws" test are deferred to Phase 1.4, where `Product` is created. 4. **Hierarchy exception:** a custom `App\Exceptions\CategoryHierarchyException` (new `app/Exceptions` folder approved). 5. **Phases doc update in this run:** the documentation phase updates Phase 1.3's spec in `docs/project-phases.md` and adds short nesting notes to Phases 3.1, 3.4, 3.5, 5.2 and 5.3.
