<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;
use Spatie\Permission\Models\Role as PermissionRole;

test('login screen can be rendered', function (): void {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('owners are redirected to the admin area after login', function (): void {
    $user = User::factory()->owner()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect('/admin');
});

test('staff are redirected to the new sale page after login', function (): void {
    $user = User::factory()->staff()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('sales.create', absolute: false));
});

test('users without a role are redirected to the staff home', function (): void {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('sales.create', absolute: false));
});

test('users with both roles are redirected to the admin area', function (): void {
    $user = User::factory()->staff()->create();
    $user->assignRole(PermissionRole::findOrCreate(Role::Owner->value, 'web'));

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/admin');
});

test('inertia login of an owner performs a hard visit to the admin area', function (): void {
    $user = User::factory()->owner()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ], ['X-Inertia' => 'true']);

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))->toEndWith('/admin');
});

test('inertia login of staff is a regular redirect', function (): void {
    $user = User::factory()->staff()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ], ['X-Inertia' => 'true'])->assertRedirect(route('sales.create', absolute: false));
});

test('the intended url is honoured after login', function (): void {
    $user = User::factory()->owner()->create();

    $this->withSession(['url.intended' => url('/settings/profile')])
        ->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(url('/settings/profile'));
});

test('json login returns the two factor flag', function (): void {
    $user = User::factory()->staff()->create();

    $this->postJson(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertOk()->assertExactJson(['two_factor' => false]);
});

test('inactive users can not authenticate with the correct password', function (): void {
    $user = User::factory()->inactive()->staff()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors(['email' => __('auth.failed')]);

    $this->assertGuest();
});

test('inactive users with a wrong password get the same error', function (): void {
    $user = User::factory()->inactive()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertSessionHasErrors(['email' => __('auth.failed')]);

    $this->assertGuest();
});

test('inactive login attempts count toward the throttle', function (): void {
    $user = User::factory()->inactive()->create();

    for ($i = 0; $i < 5; $i++) {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    }

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
});

test('a remember cookie is issued when requested', function (): void {
    $user = User::factory()->staff()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
        'remember' => true,
    ]);

    expect(collect($response->headers->getCookies())->contains(
        fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'),
    ))->toBeTrue();
});

test('users with two factor enabled are redirected to two factor challenge', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

test('users can not authenticate with invalid password', function (): void {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('users are rate limited', function (): void {
    $user = User::factory()->create();

    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});
