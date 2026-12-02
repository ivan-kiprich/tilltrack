<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateAdminPanel;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use App\Settings\ShopSettings;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

function updateShopSettings(array $values): void
{
    $settings = app(ShopSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();
    app()->forgetInstance(ShopSettings::class);
}

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
});

test('the panel brand and title show the shop name', function (): void {
    updateShopSettings(['shop_name' => 'Corner Store']);

    $response = $this->actingAs($this->owner)->get('/admin')->assertOk();

    $response->assertSee('Corner Store');
    expect($response->getContent())->toMatch('/<title>[^<]*Corner Store/');
});

test('the panel uses the app icon as brand logo and favicon', function (): void {
    $this->actingAs($this->owner)->get('/admin')
        ->assertOk()
        ->assertSee('<img src="'.asset('favicon.svg').'"', false)
        ->assertSee('<link rel="icon" href="'.asset('favicon.svg').'"', false);
});

test('a changed shop name is reflected on the next request', function (): void {
    updateShopSettings(['shop_name' => 'First Shop']);
    $this->actingAs($this->owner)->get('/admin')->assertSee('First Shop');

    updateShopSettings(['shop_name' => 'Second Shop']);
    $this->actingAs($this->owner)->get('/admin')->assertSee('Second Shop')->assertDontSee('First Shop');
});

test('the shop name is escaped', function (): void {
    updateShopSettings(['shop_name' => '<b>x</b>']);

    $this->actingAs($this->owner)->get('/admin')
        ->assertOk()
        ->assertSee('&lt;b&gt;x&lt;/b&gt;', false)
        ->assertDontSee('<b>x</b>', false);
});

test('new sale is the first item of the sales navigation group', function (): void {
    $this->actingAs($this->owner);

    $items = collect(Filament::getPanel('admin')->getNavigationItems())
        ->filter(fn ($item): bool => $item->getLabel() === 'New Sale');

    expect($items)->toHaveCount(1)
        ->and($items->first()->getUrl())->toBe(route('sales.create'))
        ->and($items->first()->getSort())->toBe(-1);

    $this->get('/admin')->assertSee(route('sales.create'), false)->assertSee('New Sale');
});

test('the sales create page is reachable by the owner', function (): void {
    $this->actingAs($this->owner)->get(route('sales.create'))->assertOk();
});

test('the topbar shows the new sale button', function (): void {
    $this->actingAs($this->owner)->get('/admin')
        ->assertSee('data-testid="topbar-new-sale"', false)
        ->assertSee('href="'.route('sales.create').'"', false);
});

test('the user menu links to the profile and posts logout to the fortify route', function (): void {
    $this->actingAs($this->owner);

    $response = $this->get('/admin')->assertOk();
    $response->assertSee(route('profile.edit'), false)->assertSee(route('logout'), false);

    $this->post(route('logout'))->assertRedirect('/');
    $this->assertGuest();
    $this->get('/admin')->assertRedirect(route('login'));
});

test('navigation groups are ordered sales inventory reports settings', function (): void {
    $labels = collect(Filament::getPanel('admin')->getNavigationGroups())
        ->map(fn ($group): string => (string) $group->getLabel())
        ->values()
        ->all();

    expect($labels)->toBe(['Sales', 'Inventory', 'Reports', 'Settings']);
});

test('default currency follows shop settings at format time', function (): void {
    updateShopSettings(['currency' => 'EUR']);
    expect(Schema::make()->getDefaultCurrency())->toBe('EUR');

    updateShopSettings(['currency' => 'GBP']);
    expect(Schema::make()->getDefaultCurrency())->toBe('GBP');
});

test('tables default to the shop currency', function (): void {
    updateShopSettings(['currency' => 'EUR']);

    $table = Table::make(Mockery::mock(Component::class, HasTable::class));

    expect($table->getDefaultCurrency())->toBe('EUR');
});

test('a missing settings table falls back to the app name and USD', function (): void {
    Illuminate\Support\Facades\Schema::drop('settings');
    app()->forgetInstance(ShopSettings::class);

    expect(Schema::make()->getDefaultCurrency())->toBe('USD');

    $this->actingAs($this->owner)->get('/admin')->assertOk()->assertSee(config('app.name'));
});

test('missing settings fall back to the app name and USD', function (): void {
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);

    expect(Schema::make()->getDefaultCurrency())->toBe('USD');

    $this->actingAs($this->owner)->get('/admin')->assertOk()->assertSee(config('app.name'));
});

test('the panel keeps persistent auth middleware', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->getAuthMiddleware())->toContain(AuthenticateAdminPanel::class)
        ->and($panel->getMiddleware())->toContain(EnsureUserIsActive::class);
});
