<?php

declare(strict_types=1);

use App\Enums\AdminNavigationGroup;

test('each group has its stored value and label', function (AdminNavigationGroup $group, string $value, string $label): void {
    expect(AdminNavigationGroup::from($value))->toBe($group)
        ->and($group->label())->toBe($label)
        ->and($group->getLabel())->toBe($label);
})->with([
    'sales' => [AdminNavigationGroup::Sales, 'sales', 'Sales'],
    'inventory' => [AdminNavigationGroup::Inventory, 'inventory', 'Inventory'],
    'reports' => [AdminNavigationGroup::Reports, 'reports', 'Reports'],
    'settings' => [AdminNavigationGroup::Settings, 'settings', 'Settings'],
]);

test('case order is the navigation order', function (): void {
    expect(array_column(AdminNavigationGroup::cases(), 'value'))
        ->toBe(['sales', 'inventory', 'reports', 'settings']);
});
