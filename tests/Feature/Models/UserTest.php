<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role as PermissionRole;
use Spatie\Permission\Traits\HasRoles;

test('a user created without is_active defaults to active', function (): void {
    $user = User::create([
        'name' => 'Jane',
        'email' => 'jane@example.com',
        'password' => 'password',
    ]);

    expect($user->is_active)->toBeTrue();
});

test('is_active is cast to a strict boolean after reload', function (): void {
    $user = User::factory()->create();

    $user->is_active = false;
    $user->save();

    expect($user->fresh()->is_active)->toBeFalse();
});

test('the user model uses the HasRoles trait', function (): void {
    expect(class_uses_recursive(User::class))->toContain(HasRoles::class);
});

test('role helpers reflect the assigned role', function (User $user, bool $isOwner, bool $isStaff): void {
    expect($user->isOwner())->toBe($isOwner)
        ->and($user->isStaff())->toBe($isStaff);
})->with([
    'owner' => fn (): array => [User::factory()->owner()->create(), true, false],
    'staff' => fn (): array => [User::factory()->staff()->create(), false, true],
    'no role' => fn (): array => [User::factory()->create(), false, false],
    'inactive owner' => fn (): array => [User::factory()->owner()->inactive()->create(), true, false],
]);

test('the owner state creates a single web owner role', function (): void {
    $user = User::factory()->owner()->create();

    $role = PermissionRole::where('name', 'owner')->get();

    expect($role)->toHaveCount(1)
        ->and($role->first()->guard_name)->toBe('web')
        ->and($user->getRoleNames()->all())->toBe(['owner']);
});

test('multiple staff users share one staff role row', function (): void {
    User::factory()->count(2)->staff()->create();

    expect(PermissionRole::where('name', 'staff')->count())->toBe(1);
});

test('staff combined with inactive produces an inactive staff user', function (): void {
    $user = User::factory()->staff()->inactive()->create();

    expect($user->isStaff())->toBeTrue()
        ->and($user->is_active)->toBeFalse();
});

test('applying owner then staff leaves only the staff role', function (): void {
    $user = User::factory()->owner()->staff()->create();

    expect($user->getRoleNames()->all())->toBe(['staff']);
});

test('the default factory user is active, verified and has no roles', function (): void {
    $user = User::factory()->create();

    expect($user->is_active)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->roles)->toHaveCount(0);
});

test('making an owner does not persist the user or assign roles', function (): void {
    $user = User::factory()->owner()->make();

    expect($user->exists)->toBeFalse()
        ->and(User::count())->toBe(0)
        ->and(PermissionRole::count())->toBe(0);
});

test('isActiveOwner is true only for an active owner', function (?string $role, bool $active, bool $expected): void {
    $factory = User::factory();
    $factory = match ($role) {
        'owner' => $factory->owner(),
        'staff' => $factory->staff(),
        default => $factory,
    };
    $user = $active ? $factory->create() : $factory->inactive()->create();

    expect($user->isActiveOwner())->toBe($expected);
})->with([
    'active owner' => ['owner', true, true],
    'inactive owner' => ['owner', false, false],
    'active staff' => ['staff', true, false],
    'no role' => [null, true, false],
]);

test('the viewSalesReports gate allows only an active owner', function (?string $role, bool $active, bool $expected): void {
    $factory = User::factory();
    $factory = match ($role) {
        'owner' => $factory->owner(),
        'staff' => $factory->staff(),
        default => $factory,
    };
    $user = $active ? $factory->create() : $factory->inactive()->create();

    expect(Gate::forUser($user)->allows('viewSalesReports'))->toBe($expected);
})->with([
    'active owner' => ['owner', true, true],
    'inactive owner' => ['owner', false, false],
    'active staff' => ['staff', true, false],
    'no role' => [null, true, false],
]);

test('the viewSalesReports gate denies guests', function (): void {
    expect(Gate::allows('viewSalesReports'))->toBeFalse();
});
