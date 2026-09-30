<?php

declare(strict_types=1);

use App\Exceptions\CategoryHierarchyException;
use App\Models\Category;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the categories table has the expected columns', function (): void {
    expect(Schema::getColumnListing('categories'))
        ->toEqualCanonicalizing(['id', 'parent_id', 'name', 'created_at', 'updated_at']);

    $columns = collect(Schema::getColumns('categories'))->keyBy('name');

    expect($columns['parent_id']['nullable'])->toBeTrue()
        ->and($columns['name']['nullable'])->toBeFalse();
});

test('the categories table has a unique name index and a parent_id index', function (): void {
    $indexes = collect(Schema::getIndexes('categories'));

    expect($indexes->contains(fn (array $i): bool => $i['columns'] === ['name'] && $i['unique']))->toBeTrue()
        ->and($indexes->contains(fn (array $i): bool => $i['columns'] === ['parent_id']))->toBeTrue();
});

test('parent_id is a self foreign key that restricts deletes', function (): void {
    $foreignKeys = Schema::getForeignKeys('categories');

    expect($foreignKeys)->toHaveCount(1)
        ->and($foreignKeys[0]['columns'])->toBe(['parent_id'])
        ->and($foreignKeys[0]['foreign_table'])->toBe('categories')
        ->and($foreignKeys[0]['foreign_columns'])->toBe(['id'])
        ->and(mb_strtolower($foreignKeys[0]['on_delete']))->toBe('restrict');
});

test('a duplicate root name is rejected', function (): void {
    Category::factory()->create(['name' => 'Cables']);

    Category::factory()->create(['name' => 'Cables']);
})->throws(UniqueConstraintViolationException::class);

test('a duplicate name is rejected even under another parent', function (): void {
    $root = Category::factory()->create(['name' => 'Cables']);

    Category::factory()->childOf($root)->create(['name' => 'Cables']);
})->throws(UniqueConstraintViolationException::class);

test('a non-existent parent is rejected by the foreign key', function (): void {
    Category::factory()->create(['parent_id' => 9999]);
})->throws(QueryException::class);

test('deleting a parent with children is refused', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->childOf($parent)->create();

    expect(fn () => $parent->delete())->toThrow(QueryException::class);

    expect(Category::query()->whereKey([$parent->id, $child->id])->count())->toBe(2);
});

test('deleting a leaf succeeds', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->childOf($parent)->create();

    $child->delete();

    $this->assertDatabaseMissing('categories', ['id' => $child->id]);
    $this->assertDatabaseHas('categories', ['id' => $parent->id]);
});

test('parent and children relations and isRoot work', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();

    expect($child->parent->is($root))->toBeTrue()
        ->and($root->children->pluck('id')->all())->toBe([$child->id])
        ->and($root->isRoot())->toBeTrue()
        ->and($child->isRoot())->toBeFalse();
});

test('the roots scope returns only root categories', function (): void {
    $root = Category::factory()->root()->create();
    Category::factory()->childOf($root)->create();

    expect(Category::roots()->pluck('id')->all())->toBe([$root->id]);
});

test('level returns 1, 2 and 3 down the tree', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();
    $grandchild = Category::factory()->childOf($child)->create();

    expect($root->level())->toBe(1)
        ->and($child->level())->toBe(2)
        ->and($grandchild->level())->toBe(3);
});

test('selfAndDescendantIds returns the whole subtree', function (): void {
    $root = Category::factory()->create();
    $childA = Category::factory()->childOf($root)->create();
    $childB = Category::factory()->childOf($root)->create();
    $grandchild = Category::factory()->childOf($childA)->create();
    Category::factory()->create();

    expect($root->selfAndDescendantIds())
        ->toEqualCanonicalizing([$root->id, $childA->id, $childB->id, $grandchild->id])
        ->and($grandchild->selfAndDescendantIds())->toBe([$grandchild->id]);
});

test('a category cannot be its own parent', function (): void {
    $category = Category::factory()->create();

    expect(fn () => $category->update(['parent_id' => $category->id]))
        ->toThrow(CategoryHierarchyException::class, 'own parent');

    expect($category->fresh()->parent_id)->toBeNull();
});

test('an indirect cycle is rejected', function (): void {
    $a = Category::factory()->create();
    $b = Category::factory()->childOf($a)->create();
    $c = Category::factory()->childOf($b)->create();

    expect(fn () => $a->update(['parent_id' => $c->id]))
        ->toThrow(CategoryHierarchyException::class, 'sub-categories');

    expect($a->fresh()->parent_id)->toBeNull();
});

test('creating a category below level 3 is rejected', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();
    $grandchild = Category::factory()->childOf($child)->create();

    expect(fn () => Category::factory()->childOf($grandchild)->create())
        ->toThrow(CategoryHierarchyException::class, 'at most 3 levels');

    expect(Category::query()->count())->toBe(3);
});

test('moving a subtree accounts for its height', function (): void {
    $r1 = Category::factory()->create();
    $x = Category::factory()->childOf($r1)->create();
    $b = Category::factory()->create();
    $c = Category::factory()->childOf($b)->create();

    expect(fn () => $b->update(['parent_id' => $x->id]))
        ->toThrow(CategoryHierarchyException::class);

    $b->update(['parent_id' => $r1->id]);

    expect($b->fresh()->parent_id)->toBe($r1->id)
        ->and($c->fresh()->level())->toBe(3);
});

test('a child can be moved to root', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();

    $child->update(['parent_id' => null]);

    expect($child->fresh()->isRoot())->toBeTrue();
});

test('renaming does not trigger a hierarchy check', function (): void {
    $root = Category::factory()->create();
    $child = Category::factory()->childOf($root)->create();

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $child->update(['name' => 'Renamed']);

    expect($child->fresh()->name)->toBe('Renamed')
        ->and($queries)->toBe(2); // update + fresh() select
});

test('parentAssignmentError reports each invalid case without writing', function (): void {
    $a = Category::factory()->create();
    $b = Category::factory()->childOf($a)->create();
    $c = Category::factory()->childOf($b)->create();
    $before = Category::query()->count();

    expect($a->parentAssignmentError(null))->toBeNull()
        ->and($a->parentAssignmentError(9999))->toBeNull()
        ->and($a->parentAssignmentError($a->id))->toBeString()
        ->and($a->parentAssignmentError($c->id))->toBeString()
        ->and((new Category)->parentAssignmentError($c->id))->toBeString()
        ->and((new Category)->parentAssignmentError($b->id))->toBeNull()
        ->and(Category::query()->count())->toBe($before);
});

test('level and parent lookups tolerate a missing parent row', function (): void {
    $category = new Category;
    $category->parent_id = 9999;

    expect($category->level())->toBe(1);
});

test('levelOfId tolerates corrupted data with a cycle or dangling parent', function (): void {
    $a = Category::factory()->create();
    $b = Category::factory()->childOf($a)->create();

    DB::statement('PRAGMA defer_foreign_keys = ON');
    DB::table('categories')->where('id', $a->id)->update(['parent_id' => $b->id]);
    DB::table('categories')->where('id', $b->id)->update(['parent_id' => 9999]);
    $orphan = Category::query()->find($b->id);

    expect($orphan->level())->toBe(1)
        ->and(Category::factory()->make()->parentAssignmentError($a->id))->toBeNull();

    DB::table('categories')->where('id', $b->id)->update(['parent_id' => $a->id]);

    expect($a->fresh()->level())->toBe(3)
        ->and($a->selfAndDescendantIds())->toEqualCanonicalizing([$a->id, $b->id]);
});

test('the factory creates many distinct names', function (): void {
    Category::factory()->count(50)->create();

    expect(Category::query()->distinct()->count('name'))->toBe(50);
});

test('names are trimmed on write', function (): void {
    $category = Category::factory()->create(['name' => '  Cables  ']);

    expect($category->fresh()->name)->toBe('Cables');
});
