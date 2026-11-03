<?php

declare(strict_types=1);

use App\Settings\ShopSettings;
use App\Support\ShopContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config(['app.name' => 'Fallback Shop', 'app.timezone' => 'Asia/Tokyo']);
});

test('stored shop settings are returned', function (): void {
    $settings = app(ShopSettings::class);
    $settings->shop_name = 'Corner Store';
    $settings->currency = 'EUR';
    $settings->timezone = 'Europe/Berlin';
    $settings->save();
    app()->forgetInstance(ShopSettings::class);

    expect(ShopContext::name())->toBe('Corner Store')
        ->and(ShopContext::currency())->toBe('EUR')
        ->and(ShopContext::timezone())->toBe('Europe/Berlin');
});

test('missing settings rows fall back to app config and USD', function (): void {
    DB::table('settings')->where('group', 'shop')->delete();
    app()->forgetInstance(ShopSettings::class);

    expect(ShopContext::name())->toBe('Fallback Shop')
        ->and(ShopContext::currency())->toBe('USD')
        ->and(ShopContext::timezone())->toBe('Asia/Tokyo');
});

test('a missing settings table falls back to app config and USD', function (): void {
    Schema::drop('settings');
    app()->forgetInstance(ShopSettings::class);

    expect(ShopContext::name())->toBe('Fallback Shop')
        ->and(ShopContext::currency())->toBe('USD')
        ->and(ShopContext::timezone())->toBe('Asia/Tokyo');
});

test('an invalid stored timezone falls back to the app timezone', function (): void {
    $settings = app(ShopSettings::class);
    $settings->timezone = 'Mars/Olympus_Mons';
    $settings->save();
    app()->forgetInstance(ShopSettings::class);

    expect(ShopContext::timezone())->toBe('Asia/Tokyo');
});
