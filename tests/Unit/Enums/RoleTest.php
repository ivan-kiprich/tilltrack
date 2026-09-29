<?php

declare(strict_types=1);

use App\Enums\Role;

test('each role has its stored value and label', function (Role $role, string $value, string $label): void {
    expect(Role::from($value))->toBe($role)
        ->and($role->label())->toBe($label);
})->with([
    'owner' => [Role::Owner, 'owner', 'Owner'],
    'staff' => [Role::Staff, 'staff', 'Staff'],
]);
