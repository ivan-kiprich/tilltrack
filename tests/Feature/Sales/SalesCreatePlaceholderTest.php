<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guests are redirected to the login page', function (): void {
    $this->get(route('sales.create'))->assertRedirect(route('login'));
});

test('active users see the placeholder page', function (): void {
    $this->actingAs(User::factory()->staff()->create());

    $this->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('sales/create'));
});
