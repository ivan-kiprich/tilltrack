<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\User;
use App\Settings\ShopSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $values
 */
function storeShopSettingsForSharedProps(array $values): void
{
    $settings = app(ShopSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

/**
 * @return list<string>
 */
function sharedPropKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }

    $keys = [];

    foreach ($value as $key => $child) {
        $keys[] = (string) $key;
        array_push($keys, ...sharedPropKeys($child));
    }

    return $keys;
}

/**
 * @return array<string, mixed>
 */
function sharedProps(TestResponse $response): array
{
    /** @var array{props: array<string, mixed>} $page */
    $page = $response->viewData('page');

    return $page['props'];
}

test('the owner receives the allow-listed user, shop context and admin shortcuts', function (): void {
    storeShopSettingsForSharedProps(['shop_name' => 'Corner Store', 'currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('name', 'Corner Store')
            ->where('auth.user', [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'is_owner' => true,
            ])
            ->where('shop', ['name' => 'Corner Store', 'currency' => 'EUR', 'timezone' => 'Europe/Berlin'])
            ->where('adminUrl', url('/admin'))
            ->where('lowStockCount', 0));
});

test('the owner low stock count includes low and out of stock active products only', function (): void {
    Product::factory()->lowStock()->create();
    Product::factory()->outOfStock()->create();
    Product::factory()->withThreshold(10)->create(['quantity' => 10]);
    Product::factory()->create(['quantity' => 50]);
    Product::factory()->lowStock()->create()->delete();
    Product::factory()->outOfStock()->create()->delete();

    $this->actingAs(User::factory()->owner()->create())
        ->get(route('sales.create'))
        ->assertInertia(fn (Assert $page): Assert => $page->where('lowStockCount', 3));
});

test('staff receive no owner-only props', function (): void {
    Product::factory()->outOfStock()->create();
    $staff = User::factory()->staff()->create();

    $this->actingAs($staff)
        ->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('auth.user', [
                'id' => $staff->id,
                'name' => $staff->name,
                'email' => $staff->email,
                'is_owner' => false,
            ])
            ->where('lowStockCount', null)
            ->where('adminUrl', null));
});

test('a user without a role is treated as staff', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('sales.create'))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('auth.user.is_owner', false)
            ->where('lowStockCount', null)
            ->where('adminUrl', null));
});

test('staff props contain no cost or profit fields', function (): void {
    Product::factory()->lowStock()->create();

    $response = $this->actingAs(User::factory()->staff()->create())->get(route('sales.create'));

    expect(sharedPropKeys(sharedProps($response)))
        ->not->toContain('purchase_price')
        ->not->toContain('total_cost')
        ->not->toContain('unit_cost')
        ->not->toContain('profit');
});

test('guests on the login page get no user or owner-only props', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('auth.user', null)
            ->where('lowStockCount', null)
            ->where('adminUrl', null)
            ->has('shop'));
});

test('missing shop settings fall back without breaking the owner page', function (): void {
    config(['app.name' => 'Fallback Shop', 'app.timezone' => 'Asia/Tokyo']);
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);

    $this->actingAs(User::factory()->owner()->create())
        ->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('name', 'Fallback Shop')
            ->where('shop', ['name' => 'Fallback Shop', 'currency' => 'USD', 'timezone' => 'Asia/Tokyo'])
            ->where('lowStockCount', null)
            ->where('adminUrl', url('/admin')));
});

test('a missing settings table falls back without breaking the owner page', function (): void {
    config(['app.name' => 'Fallback Shop']);
    Schema::drop('settings');
    app()->forgetInstance(ShopSettings::class);

    $this->actingAs(User::factory()->owner()->create())
        ->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('shop.name', 'Fallback Shop')
            ->where('shop.currency', 'USD')
            ->where('lowStockCount', null));
});

test('an invalid stored timezone falls back to the app timezone', function (): void {
    config(['app.timezone' => 'Asia/Tokyo']);
    storeShopSettingsForSharedProps(['timezone' => 'Mars/Olympus_Mons']);

    $this->actingAs(User::factory()->staff()->create())
        ->get(route('sales.create'))
        ->assertInertia(fn (Assert $page): Assert => $page->where('shop.timezone', 'Asia/Tokyo'));
});
