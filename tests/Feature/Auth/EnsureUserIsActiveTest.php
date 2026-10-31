<?php

declare(strict_types=1);

use App\Models\User;

test('a deactivated user is logged out and sent to login', function (): void {
    $user = User::factory()->staff()->create();
    $this->actingAs($user);

    $user->forceFill(['is_active' => false])->save();

    $this->get(route('profile.edit'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Your session has ended. Please sign in again.');

    $this->assertGuest();
});

test('json requests of a deactivated user get 401', function (): void {
    $user = User::factory()->staff()->create();
    $this->actingAs($user);
    $user->forceFill(['is_active' => false])->save();

    $this->getJson(route('profile.edit'))->assertUnauthorized();

    $this->assertGuest();
});

test('non-get requests of a deactivated user are redirected with 303 and change nothing', function (): void {
    $user = User::factory()->staff()->create(['name' => 'Original']);
    $this->actingAs($user);
    $user->forceFill(['is_active' => false])->save();

    $this->patch(route('profile.update'), ['name' => 'Changed', 'email' => $user->email])
        ->assertStatus(303)
        ->assertRedirect(route('login'));

    expect($user->fresh()->name)->toBe('Original');
});

test('active users and guests are untouched', function (): void {
    $this->get(route('login'))->assertOk();

    $this->actingAs(User::factory()->staff()->create());

    $this->get(route('profile.edit'))->assertOk();
    $this->assertAuthenticated();
});

test('a deactivated user can reach the login page without a redirect loop', function (): void {
    $user = User::factory()->inactive()->create();
    $this->actingAs($user);

    $this->followingRedirects()->get(route('login'))->assertOk();
    $this->assertGuest();
});

test('a remember me cookie of a deactivated user does not restore the session', function (): void {
    $user = User::factory()->staff()->create(['password' => 'password']);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
        'remember' => true,
    ]);
    $cookieName = collect($response->headers->getCookies())
        ->first(fn ($cookie): bool => str_starts_with((string) $cookie->getName(), 'remember_web_'));
    expect($cookieName)->not->toBeNull();

    $user->forceFill(['is_active' => false])->save();
    auth()->forgetGuards();

    $this->flushSession()
        ->withUnencryptedCookie($cookieName->getName(), $cookieName->getValue())
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});
