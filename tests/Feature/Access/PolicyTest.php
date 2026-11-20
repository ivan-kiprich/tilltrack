<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Role as PermissionRole;

function userWith(string $kind): User
{
    return match ($kind) {
        'owner' => User::factory()->owner()->create(),
        'staff' => User::factory()->staff()->create(),
        'both' => tap(User::factory()->owner()->create(), fn (User $u) => $u->assignRole(PermissionRole::findOrCreate('staff', 'web'))),
        default => User::factory()->create(),
    };
}

$crud = ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete'];

dataset('ownerOnlyModels', [
    'category' => fn () => Category::factory()->create(),
    'stock receipt' => fn () => StockReceipt::factory()->create(),
    'user' => fn () => User::factory()->create(),
]);

test('owner-only models allow every ability to owners only', function (Closure $make) use ($crud): void {
    $model = $make();

    foreach ($crud as $ability) {
        $args = in_array($ability, ['viewAny', 'create'], true) ? $model::class : $model;
        expect(userWith('owner')->can($ability, $args))->toBeTrue("owner $ability")
            ->and(userWith('both')->can($ability, $args))->toBeTrue("both $ability")
            ->and(userWith('staff')->can($ability, $args))->toBeFalse("staff $ability")
            ->and(userWith('none')->can($ability, $args))->toBeFalse("none $ability");
    }
})->with('ownerOnlyModels');

test('products are readable by staff but writable by owners only', function () use ($crud): void {
    $product = Product::factory()->create();

    foreach ($crud as $ability) {
        $args = in_array($ability, ['viewAny', 'create'], true) ? Product::class : $product;
        $staffAllowed = in_array($ability, ['viewAny', 'view'], true);

        expect(userWith('owner')->can($ability, $args))->toBeTrue()
            ->and(userWith('staff')->can($ability, $args))->toBe($staffAllowed)
            ->and(userWith('none')->can($ability, $args))->toBeFalse();
    }
});

test('only owners may import products', function (): void {
    expect(userWith('owner')->can('import', Product::class))->toBeTrue()
        ->and(userWith('both')->can('import', Product::class))->toBeTrue()
        ->and(userWith('staff')->can('import', Product::class))->toBeFalse()
        ->and(userWith('none')->can('import', Product::class))->toBeFalse();
});

test('only owners may refund sales', function (): void {
    $staff = userWith('staff');
    $own = Sale::factory()->create(['user_id' => $staff->id]);

    expect(userWith('owner')->can('refund', $own))->toBeTrue()
        ->and(userWith('both')->can('refund', $own))->toBeTrue()
        ->and($staff->can('refund', $own))->toBeFalse()
        ->and(userWith('none')->can('refund', $own))->toBeFalse();
});

test('staff may create sales and view only their own', function (): void {
    $staff = userWith('staff');
    $own = Sale::factory()->create(['user_id' => $staff->id]);
    $other = Sale::factory()->create();

    expect($staff->can('create', Sale::class))->toBeTrue()
        ->and($staff->can('view', $own))->toBeTrue()
        ->and($staff->can('view', $other))->toBeFalse()
        ->and($staff->can('viewAny', Sale::class))->toBeFalse()
        ->and($staff->can('update', $own))->toBeFalse()
        ->and($staff->can('delete', $own))->toBeFalse()
        ->and(userWith('none')->can('create', Sale::class))->toBeFalse()
        ->and(userWith('owner')->can('view', $other))->toBeTrue();
});

test('stock movements are immutable for everyone', function (): void {
    $movement = StockMovement::factory()->create();
    $owner = userWith('owner');

    expect($owner->can('viewAny', StockMovement::class))->toBeTrue()
        ->and($owner->can('view', $movement))->toBeTrue()
        ->and($owner->can('create', StockMovement::class))->toBeTrue()
        ->and(userWith('staff')->can('viewAny', StockMovement::class))->toBeFalse();

    foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
        expect($owner->can($ability, $movement))->toBeFalse($ability);
    }
});

test('owners cannot delete themselves or users who recorded sales', function (): void {
    $owner = userWith('owner');
    $withSales = User::factory()->create();
    Sale::factory()->create(['user_id' => $withSales->id]);
    $clean = User::factory()->create();

    expect($owner->can('delete', $owner))->toBeFalse()
        ->and($owner->can('forceDelete', $owner))->toBeFalse()
        ->and($owner->can('delete', $withSales))->toBeFalse()
        ->and($owner->can('forceDelete', $withSales))->toBeFalse()
        ->and($owner->can('delete', $clean))->toBeTrue()
        ->and($owner->can('update', $owner))->toBeTrue();
});

test('only active owners can access the admin panel', function (): void {
    $panel = Filament::getPanel('admin');

    expect(User::factory()->owner()->create()->canAccessPanel($panel))->toBeTrue()
        ->and(User::factory()->owner()->inactive()->create()->canAccessPanel($panel))->toBeFalse()
        ->and(User::factory()->staff()->create()->canAccessPanel($panel))->toBeFalse()
        ->and(User::factory()->create()->canAccessPanel($panel))->toBeFalse();
});

test('nobody may update, delete, restore or force delete sales', function (): void {
    $sale = Sale::factory()->create();
    $owner = userWith('owner');

    foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
        expect($owner->can($ability, $sale))->toBeFalse($ability)
            ->and(userWith('staff')->can($ability, $sale))->toBeFalse($ability)
            ->and(userWith('none')->can($ability, $sale))->toBeFalse($ability);
    }

    expect($owner->can('view', $sale))->toBeTrue()
        ->and($owner->can('viewAny', Sale::class))->toBeTrue();
});

test('only owners may void sales', function (): void {
    $staff = userWith('staff');
    $sale = Sale::factory()->create(['user_id' => $staff->id]);

    expect(userWith('owner')->can('void', $sale))->toBeTrue()
        ->and(userWith('both')->can('void', $sale))->toBeTrue()
        ->and($staff->can('void', $sale))->toBeFalse()
        ->and(userWith('none')->can('void', $sale))->toBeFalse();
});
