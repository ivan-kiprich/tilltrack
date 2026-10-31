<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;

test('guests are redirected to the login page', function (): void {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('owners are redirected to the admin area', function (): void {
    $this->actingAs(User::factory()->owner()->create());

    $this->get(route('dashboard'))->assertRedirect('/admin');
});

test('staff are redirected to the new sale page', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    $this->get(route('dashboard'))->assertRedirect(route('sales.create', absolute: false));
});

test('users without a role are redirected to the staff home', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))->assertRedirect(route('sales.create', absolute: false));
});

test('inertia visits of owners to the dashboard are hard visits to the admin area', function (): void {
    $this->actingAs(User::factory()->owner()->create());

    $response = $this->get(route('dashboard'), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))->toEndWith('/admin');
});

test('the dashboard ignores the intended url', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    $this->withSession(['url.intended' => url('/settings/profile')])
        ->get(route('dashboard'))
        ->assertRedirect(route('sales.create', absolute: false));
});
