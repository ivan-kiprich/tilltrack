<?php

declare(strict_types=1);

use App\Enums\Currency;
use App\Filament\Pages\ManageShop;
use App\Models\Product;
use App\Models\User;
use App\Settings\ShopSettings;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
});

/**
 * @return array<string, mixed>
 */
function validShopForm(array $overrides = []): array
{
    return array_merge([
        'shop_name' => 'Corner Store',
        'currency' => 'EUR',
        'timezone' => 'Europe/Berlin',
        'low_stock_threshold' => 9,
    ], $overrides);
}

function storedShopSettings(): ShopSettings
{
    app()->forgetInstance(ShopSettings::class);

    return app(ShopSettings::class);
}

test('the form is pre-filled with the stored values', function (): void {
    $stored = storedShopSettings();

    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->assertSchemaStateSet([
            'shop_name' => $stored->shop_name,
            'currency' => $stored->currency,
            'timezone' => $stored->timezone,
            'low_stock_threshold' => $stored->low_stock_threshold,
        ]);
});

test('the owner can update all settings and they persist', function (): void {
    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm())
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $settings = storedShopSettings();

    expect($settings->shop_name)->toBe('Corner Store')
        ->and($settings->currency)->toBe('EUR')
        ->and($settings->timezone)->toBe('Europe/Berlin')
        ->and($settings->low_stock_threshold)->toBe(9);
});

test('a threshold of zero can be saved', function (): void {
    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm(['low_stock_threshold' => 0]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect(storedShopSettings()->low_stock_threshold)->toBe(0);
});

test('invalid values are rejected and nothing is stored', function (string $field, mixed $value): void {
    $before = storedShopSettings()->toArray();

    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm([$field => $value]))
        ->call('save')
        ->assertHasFormErrors([$field]);

    expect(storedShopSettings()->toArray())->toBe($before);
})->with([
    'negative threshold' => ['low_stock_threshold', -1],
    'decimal threshold' => ['low_stock_threshold', 1.5],
    'text threshold' => ['low_stock_threshold', 'abc'],
    'empty threshold' => ['low_stock_threshold', ''],
    'too large threshold' => ['low_stock_threshold', 70000],
    'unknown timezone' => ['timezone', 'Mars/Olympus'],
    'empty timezone' => ['timezone', ''],
    'unknown currency' => ['currency', 'XYZ'],
    'lowercase currency' => ['currency', 'usd'],
    'empty currency' => ['currency', ''],
    'empty name' => ['shop_name', ''],
    'blank name' => ['shop_name', '   '],
]);

test('staff cannot open the page', function (): void {
    $this->actingAs(User::factory()->staff()->create())->get('/admin/manage-shop')->assertForbidden();
});

test('guests are redirected to login', function (): void {
    $this->get('/admin/manage-shop')->assertRedirect(route('login'));
});

test('staff cannot use the page component', function (): void {
    Livewire::actingAs(User::factory()->staff()->create())
        ->test(ManageShop::class)
        ->assertForbidden();
});

test('an inactive owner cannot use the page', function (): void {
    $this->actingAs(User::factory()->owner()->inactive()->create())
        ->get('/admin/manage-shop')
        ->assertRedirect(route('login'));
});

test('the new shop name shows in the panel after saving', function (): void {
    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm(['shop_name' => 'Brand New Shop']))
        ->call('save');

    app()->forgetInstance(ShopSettings::class);

    $this->actingAs($this->owner)->get('/admin')->assertSee('Brand New Shop');
});

test('currencies have a code and a label', function (): void {
    expect(Currency::Usd->label())->toBe('USD - US dollar')
        ->and(Currency::Jpy->getLabel())->toBe('JPY - Japanese yen');
});

test('the low-stock threshold drives the low-stock check', function (): void {
    $global = Product::factory()->create(['quantity' => 8]);
    $overridden = Product::factory()->withThreshold(2)->create(['quantity' => 8]);

    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm(['low_stock_threshold' => 10]))
        ->call('save');

    app()->forgetInstance(ShopSettings::class);

    expect($global->fresh()->isLowStock())->toBeTrue()
        ->and($overridden->fresh()->isLowStock())->toBeFalse();

    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm(['low_stock_threshold' => 0]))
        ->call('save');

    app()->forgetInstance(ShopSettings::class);

    expect($global->fresh()->isLowStock())->toBeFalse();
});

test('the display timezone follows the settings while storage stays UTC', function (): void {
    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm())
        ->call('save');

    app()->forgetInstance(ShopSettings::class);

    $this->actingAs($this->owner)->get('/admin')->assertOk();

    expect(FilamentTimezone::get())->toBe('Europe/Berlin')
        ->and(config('app.timezone'))->toBe('UTC')
        ->and(now()->tzName)->toBe('UTC');
});

test('the display timezone falls back to the app timezone when settings are missing', function (): void {
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);

    expect(FilamentTimezone::get())->toBe('UTC');
});

test('a changed setting is written to the activity log', function (): void {
    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm(['low_stock_threshold' => 5]))
        ->call('save');

    Activity::query()->delete();
    app()->forgetInstance(ShopSettings::class);

    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm(['low_stock_threshold' => 9]))
        ->call('save');

    $entries = Activity::query()->where('log_name', 'settings')->get();

    expect($entries)->toHaveCount(1);

    $entry = $entries->first();

    expect($entry->causer_id)->toBe($this->owner->id)
        ->and($entry->properties->toArray())->toBe([
            'old' => ['low_stock_threshold' => 5],
            'attributes' => ['low_stock_threshold' => 9],
        ]);
});

test('saving without changes writes no activity entry', function (): void {
    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm())
        ->call('save');

    Activity::query()->delete();
    app()->forgetInstance(ShopSettings::class);

    Livewire::actingAs($this->owner)
        ->test(ManageShop::class)
        ->fillForm(validShopForm())
        ->call('save');

    expect(Activity::query()->where('log_name', 'settings')->count())->toBe(0);
});
