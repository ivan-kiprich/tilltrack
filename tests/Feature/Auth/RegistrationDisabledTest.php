<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

test('registration page is not available to guests', function (): void {
    $this->get('/register')->assertNotFound();
});

test('registration submission is rejected and creates no user', function (): void {
    $before = User::count();

    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
    expect(User::count())->toBe($before);
});

test('registration and verification routes are not registered', function (): void {
    foreach (['register', 'register.store', 'verification.notice', 'verification.verify', 'verification.send'] as $name) {
        expect(Route::has($name))->toBeFalse();
    }
});

test('unverified users can access protected pages', function (): void {
    $this->actingAs(User::factory()->unverified()->staff()->create());

    $this->get(route('sales.create'))->assertOk();
    $this->get(route('security.edit'))->assertOk();
    $this->get(route('appearance.edit'))->assertOk();
});

test('email verification endpoints are not available', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get('/email/verify')->assertNotFound();
    $this->post('/email/verification-notification')->assertNotFound();
});

test('user model does not require email verification', function (): void {
    expect(new User)->not->toBeInstanceOf(MustVerifyEmail::class);
});

test('profile page does not expose mustVerifyEmail', function (): void {
    $this->actingAs(User::factory()->unverified()->create());

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->missing('mustVerifyEmail'));
});

test('changing email sends no verification notification', function (): void {
    Notification::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => $user->name,
        'email' => 'new-address@example.com',
    ]);

    Notification::assertNothingSent();
});
