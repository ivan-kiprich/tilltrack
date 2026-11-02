<?php

declare(strict_types=1);

use App\Models\User;
use Spatie\Activitylog\Models\Activity;

test('profile page is displayed', function (): void {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated', function (): void {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when the email address is unchanged', function (): void {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('account deletion route does not exist and the account survives a delete attempt', function (User $user): void {
    $this->actingAs($user)
        ->delete('/settings/profile', ['password' => 'password'])
        ->assertStatus(405);

    expect($user->fresh())->not->toBeNull();
    $this->assertAuthenticatedAs($user);
})->with([
    'owner' => fn () => User::factory()->owner()->create(),
    'staff' => fn () => User::factory()->staff()->create(),
]);

test('profile destroy route is not registered', function (): void {
    expect(Route::has('profile.destroy'))->toBeFalse();
});

test('staff can view the profile page and update name and email', function (): void {
    $staff = User::factory()->staff()->create();

    $this->actingAs($staff)
        ->get(route('profile.edit'))
        ->assertInertia(fn ($page) => $page->component('settings/profile'));

    $this->actingAs($staff)
        ->patch(route('profile.update'), ['name' => 'New Name', 'email' => 'new@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($staff->refresh()->name)->toBe('New Name')
        ->and($staff->email)->toBe('new@example.com');
});

test('email already used by another user is rejected', function (): void {
    $other = User::factory()->create();
    $user = User::factory()->staff()->create();
    $originalEmail = $user->email;

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Changed', 'email' => $other->email])
        ->assertSessionHasErrors('email');

    expect($user->fresh()->email)->toBe($originalEmail);
});

test('staff self edit is recorded in the activity log with name and email only', function (): void {
    $staff = User::factory()->staff()->create();

    $this->actingAs($staff)
        ->patch(route('profile.update'), ['name' => 'Logged Name', 'email' => 'logged@example.com']);

    $activity = Activity::query()
        ->where('log_name', 'users')
        ->where('event', 'updated')
        ->where('subject_id', $staff->id)
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($staff->id)
        ->and(array_keys($activity->attribute_changes['attributes']))->toEqualCanonicalizing(['name', 'email']);
});

test('user can resubmit their own current email', function (): void {
    $user = User::factory()->staff()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Same Email', 'email' => $user->email])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->name)->toBe('Same Email');
});
