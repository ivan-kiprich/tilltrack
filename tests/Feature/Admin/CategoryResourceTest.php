<?php

declare(strict_types=1);

use App\Actions\Categories\DeleteCategory;
use App\Actions\Categories\SaveCategory;
use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

test('owner lists categories with rolled-up active product counts', function (): void {
    $parent = Category::factory()->create(['name' => 'Drinks']);
    $child = Category::factory()->childOf($parent)->create(['name' => 'Juice']);
    Product::factory()->count(2)->create(['category_id' => $parent->id]);
    Product::factory()->count(3)->create(['category_id' => $child->id]);
    Product::factory()->create(['category_id' => $child->id])->delete();

    Livewire::test(ListCategories::class)
        ->assertCanSeeTableRecords([$parent, $child])
        ->assertTableColumnStateSet('products_count', 5, $parent)
        ->assertTableColumnStateSet('products_count', 3, $child)
        ->assertTableColumnStateSet('level', 1, $parent)
        ->assertTableColumnStateSet('level', 2, $child)
        ->assertTableColumnStateSet('parent.name', 'Drinks', $child);
});

test('the table has no bulk actions', function (): void {
    Category::factory()->create();

    Livewire::test(ListCategories::class)->assertActionDoesNotExist(TestAction::make('delete')->table()->bulk());
});

test('owner creates a root and a child category', function (): void {
    Livewire::test(CreateCategory::class)
        ->fillForm(['name' => '  Snacks  '])
        ->call('create')
        ->assertHasNoFormErrors();

    $root = Category::where('name', 'Snacks')->firstOrFail();
    expect($root->parent_id)->toBeNull();

    Livewire::test(CreateCategory::class)
        ->fillForm(['name' => 'Chips', 'parent_id' => $root->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Category::where('name', 'Chips')->firstOrFail()->parent_id)->toBe($root->id);
});

test('owner renames a category and own name passes', function (): void {
    $category = Category::factory()->create(['name' => 'Old']);

    Livewire::test(EditCategory::class, ['record' => $category->getKey()])
        ->fillForm(['name' => 'old'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($category->refresh()->name)->toBe('old');

    Livewire::test(EditCategory::class, ['record' => $category->getKey()])
        ->fillForm(['name' => ' New '])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($category->refresh()->name)->toBe('New');
});

test('duplicate names fail validation on create and edit', function (string $name): void {
    Category::factory()->create(['name' => 'Drinks']);
    $other = Category::factory()->create(['name' => 'Other']);

    Livewire::test(CreateCategory::class)
        ->fillForm(['name' => $name])
        ->call('create')
        ->assertHasFormErrors(['name']);

    Livewire::test(EditCategory::class, ['record' => $other->getKey()])
        ->fillForm(['name' => $name])
        ->call('save')
        ->assertHasFormErrors(['name']);

    expect(Category::count())->toBe(2);
})->with(['same' => 'Drinks', 'case' => 'dRINKS', 'spaces' => '  Drinks  ']);

test('forged parent values yield a parent_id error and persist nothing', function (): void {
    $a = Category::factory()->create();
    $b = Category::factory()->childOf($a)->create();
    $c = Category::factory()->childOf($b)->create();

    $forge = fn (Category $record, mixed $parent) => Livewire::test(EditCategory::class, ['record' => $record->getKey()])
        ->set('data.parent_id', $parent)
        ->set('data.name', $record->name)
        ->call('save');

    $forge($a, $a->id)->assertHasErrors(['data.parent_id']);
    $forge($a, $c->id)->assertHasErrors(['data.parent_id']);
    $forge($a, 999999)->assertHasErrors(['data.parent_id']);
    $forge($a, 'abc')->assertHasErrors(['data.parent_id']);

    $fourth = Category::factory()->create();
    $forge($fourth, $c->id)->assertHasErrors(['data.parent_id']);

    expect($a->refresh()->parent_id)->toBeNull()
        ->and($fourth->refresh()->parent_id)->toBeNull();
});

test('forged parent on create is rejected', function (): void {
    $a = Category::factory()->create();
    $b = Category::factory()->childOf($a)->create();
    $c = Category::factory()->childOf($b)->create();

    Livewire::test(CreateCategory::class)
        ->set('data.name', 'Deep')
        ->set('data.parent_id', $c->id)
        ->call('create')
        ->assertHasErrors(['data.parent_id']);

    expect(Category::where('name', 'Deep')->exists())->toBeFalse();
});

test('parent options exclude self, descendants and too-deep candidates', function (): void {
    $a = Category::factory()->create(['name' => 'A']);
    $b = Category::factory()->childOf($a)->create(['name' => 'B']);
    $c = Category::factory()->childOf($b)->create(['name' => 'C']);
    $d = Category::factory()->create(['name' => 'D']);

    expect(Category::parentOptionsFor($a))->toBe([])
        ->and(Category::parentOptionsFor($b))->toBe([$a->id => 'A', $d->id => 'D'])
        ->and(Category::parentOptionsFor($d))->toBe([$a->id => 'A', $b->id => 'A > B'])
        ->and(Category::parentOptionsFor(null))->toBe([$a->id => 'A', $b->id => 'A > B', $d->id => 'D'])
        ->and(Category::parentOptionsFor($c))->toHaveKeys([$a->id, $d->id]);
});

test('owner deletes an empty leaf category', function (): void {
    $category = Category::factory()->create();

    Livewire::test(ListCategories::class)
        ->callAction(TestAction::make('deleteCategory')->table($category))
        ->assertNotified('Category deleted');

    expect(Category::find($category->id))->toBeNull();
});

test('deleting is refused with active products, archived products, or children', function (string $case): void {
    $category = Category::factory()->create();

    match ($case) {
        'active' => Product::factory()->create(['category_id' => $category->id]),
        'archived' => Product::factory()->create(['category_id' => $category->id])->delete(),
        'children' => Category::factory()->childOf($category)->create(),
    };

    Livewire::test(ListCategories::class)
        ->callAction(TestAction::make('deleteCategory')->table($category))
        ->assertNotified('Category cannot be deleted');

    expect(Category::find($category->id))->not->toBeNull();
})->with(['active', 'archived', 'children']);

test('a foreign key race on delete is reported as a refusal', function (): void {
    $category = Category::factory()->create();

    Category::deleting(function (): void {
        throw new QueryException('sqlite', 'delete', [], new Exception('fk', 23000));
    });

    expect(app(DeleteCategory::class)->handle($this->owner, $category))->toBe(DeleteCategory::HAS_PRODUCTS);
});

test('unrelated database errors on delete are not swallowed', function (): void {
    $category = Category::factory()->create();

    Category::deleting(function (): void {
        throw new QueryException('sqlite', 'delete', [], new Exception('boom', 1));
    });

    app(DeleteCategory::class)->handle($this->owner, $category);
})->throws(QueryException::class);

test('a unique violation on save is mapped to a name error', function (): void {
    Category::saving(function (): void {
        throw new UniqueConstraintViolationException('sqlite', 'insert', [], new Exception('unique'));
    });

    app(SaveCategory::class)->handle($this->owner, null, ['name' => 'X']);
})->throws(ValidationException::class);

test('the action maps a hierarchy violation to a parent_id error', function (): void {
    $parent = Category::factory()->create();
    $child = Category::factory()->childOf($parent)->create();

    expect(fn () => app(SaveCategory::class)->handle($this->owner, $parent, ['name' => $parent->name, 'parent_id' => $child->id]))
        ->toThrow(ValidationException::class);
    expect($parent->refresh()->parent_id)->toBeNull();
});

test('action validation errors surface on the create and edit pages', function (): void {
    $category = Category::factory()->create();

    Category::saving(function (): void {
        throw new UniqueConstraintViolationException('sqlite', 'insert', [], new Exception('unique'));
    });

    Livewire::test(CreateCategory::class)
        ->fillForm(['name' => 'Racy'])
        ->call('create')
        ->assertHasErrors(['data.name']);

    Livewire::test(EditCategory::class, ['record' => $category->getKey()])
        ->fillForm(['name' => 'Racy edit'])
        ->call('save')
        ->assertHasErrors(['data.name']);
});

test('staff cannot reach the pages or the actions', function (): void {
    $staff = User::factory()->staff()->create();
    $category = Category::factory()->create();

    $this->actingAs($staff);

    $this->get('/admin/categories')->assertForbidden();
    $this->get('/admin/categories/create')->assertForbidden();
    $this->get("/admin/categories/{$category->id}/edit")->assertForbidden();

    expect(fn () => app(SaveCategory::class)->handle($staff, null, ['name' => 'X']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveCategory::class)->handle($staff, $category, ['name' => 'X']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteCategory::class)->handle($staff, $category))->toThrow(AuthorizationException::class);
});
