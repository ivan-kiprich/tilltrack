<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateAdminPanel;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Spatie\Permission\Models\Role as PermissionRole;

beforeEach(function (): void {
    Route::middleware(['web', 'auth', 'role:owner'])
        ->get('__test/owner-only', fn () => response('ok'));
});

dataset('ownerOnlyRoutes', [
    // Later phases append their owner-only routes here.
    'test route' => '/__test/owner-only',
    'admin panel' => '/admin',
    'manage shop' => '/admin/manage-shop',
    'categories' => '/admin/categories',
    'products' => '/admin/products',
    'create product' => '/admin/products/create',
    'receive stock' => '/admin/receive-stock',
    'stock movements' => '/admin/stock-movements',
]);

test('guests are redirected to login from owner-only routes', function (string $uri): void {
    $this->get($uri)->assertRedirect(route('login'));
})->with('ownerOnlyRoutes');

test('staff get 403 on owner-only routes', function (string $uri): void {
    $this->actingAs(User::factory()->staff()->create())->get($uri)->assertForbidden();
})->with('ownerOnlyRoutes');

test('owners can open owner-only routes', function (string $uri): void {
    $this->actingAs(User::factory()->owner()->create())->get($uri)->assertOk();
})->with('ownerOnlyRoutes');

test('the admin panel remembers the intended url for guests', function (): void {
    $this->get('/admin')->assertRedirect(route('login'));

    expect(session('url.intended'))->toEndWith('/admin');
});

test('users without a role get 403 on the admin panel', function (): void {
    $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
});

test('users holding both roles can open the admin panel', function (): void {
    $user = User::factory()->owner()->create();
    $user->assignRole(PermissionRole::findOrCreate('staff', 'web'));

    $this->actingAs($user)->get('/admin')->assertOk();
});

test('the admin panel auth check is re-applied on livewire update requests', function (): void {
    expect(Livewire::getPersistentMiddleware())->toContain(AuthenticateAdminPanel::class);
});

test('an inactive owner is signed out of the admin panel', function (): void {
    $user = User::factory()->owner()->inactive()->create();

    $this->actingAs($user)->get('/admin')->assertRedirect(route('login'));

    $this->assertGuest();
});
