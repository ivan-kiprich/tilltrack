<?php

declare(strict_types=1);

use App\Actions\Users\ChangeUserActivation;
use App\Actions\Users\ResetStaffPassword;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role as PermissionRole;

function livewire(string $component, array $params = []): Testable
{
    return Livewire::test($component, $params);
}

beforeEach(function (): void {
    $this->owner = User::factory()->owner()->create();
    $this->actingAs($this->owner);
});

function userActivities(User $user, ?string $event = null)
{
    return Activity::query()
        ->where('subject_type', $user->getMorphClass())
        ->where('subject_id', $user->getKey())
        ->when($event, fn ($q) => $q->where('event', $event))
        ->get();
}

test('owner creates a staff user with the staff role', function (): void {
    PermissionRole::query()->where('name', 'staff')->delete();

    livewire(CreateUser::class)
        ->assertFormFieldDoesNotExist('roles')
        ->assertFormFieldDoesNotExist('is_active')
        ->fillForm([
            'name' => 'Sam Staff',
            'email' => 'sam@example.com',
            'password' => 'Str0ng-Passw0rd!x',
            'password_confirmation' => 'Str0ng-Passw0rd!x',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::where('email', 'sam@example.com')->firstOrFail();

    expect($user->is_active)->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe(['staff'])
        ->and(Hash::check('Str0ng-Passw0rd!x', $user->password))->toBeTrue();
});

test('create validation rejects bad input', function (array $data, string $field): void {
    User::factory()->staff()->create(['email' => 'taken@example.com']);

    livewire(CreateUser::class)
        ->fillForm($data + [
            'name' => 'Sam',
            'email' => 'sam@example.com',
            'password' => 'Str0ng-Passw0rd!x',
            'password_confirmation' => 'Str0ng-Passw0rd!x',
        ])
        ->call('create')
        ->assertHasFormErrors([$field]);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'missing email' => [['email' => ''], 'email'],
    'missing password' => [['password' => '', 'password_confirmation' => ''], 'password'],
    'duplicate email' => [['email' => 'taken@example.com'], 'email'],
    'mismatched confirmation' => [['password_confirmation' => 'different'], 'password'],
    'weak password' => [['password' => 'abc', 'password_confirmation' => 'abc'], 'password'],
]);

test('owner edits name and email, edit form has no sensitive fields', function (): void {
    $staff = User::factory()->staff()->create();

    livewire(EditUser::class, ['record' => $staff->getKey()])
        ->assertFormFieldDoesNotExist('password')
        ->assertFormFieldDoesNotExist('roles')
        ->assertFormFieldDoesNotExist('is_active')
        ->fillForm(['name' => 'New Name', 'email' => 'new@example.com'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($staff->refresh()->name)->toBe('New Name')->and($staff->email)->toBe('new@example.com');
});

test('edit allows own email and rejects duplicates', function (): void {
    $staff = User::factory()->staff()->create();

    livewire(EditUser::class, ['record' => $staff->getKey()])
        ->fillForm(['name' => 'Same Email', 'email' => $staff->email])
        ->call('save')
        ->assertHasNoFormErrors();

    livewire(EditUser::class, ['record' => $staff->getKey()])
        ->fillForm(['email' => $this->owner->email])
        ->call('save')
        ->assertHasFormErrors(['email']);
});

test('owner may edit own name and email', function (): void {
    livewire(EditUser::class, ['record' => $this->owner->getKey()])
        ->fillForm(['name' => 'Boss'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->owner->refresh()->name)->toBe('Boss');
});

test('reset password changes the credentials', function (): void {
    $staff = User::factory()->staff()->create(['password' => 'OldPassw0rd!xyz']);

    livewire(ListUsers::class)
        ->callAction(TestAction::make('resetPassword')->table($staff), [
            'password' => 'NewPassw0rd!xyz',
            'password_confirmation' => 'NewPassw0rd!xyz',
        ])
        ->assertHasNoFormErrors();

    Auth::logout();

    expect(Auth::attempt(['email' => $staff->email, 'password' => 'NewPassw0rd!xyz']))->toBeTrue();
    Auth::logout();
    expect(Auth::attempt(['email' => $staff->email, 'password' => 'OldPassw0rd!xyz']))->toBeFalse();

    $this->post('/login', ['email' => $staff->email, 'password' => 'NewPassw0rd!xyz'])->assertRedirect();
    $this->assertAuthenticatedAs($staff);
});

test('reset password rejects mismatched and weak input', function (array $data): void {
    $staff = User::factory()->staff()->create(['password' => 'OldPassw0rd!xyz']);

    livewire(ListUsers::class)
        ->callAction(TestAction::make('resetPassword')->table($staff), $data)
        ->assertHasFormErrors();

    expect(Hash::check('OldPassw0rd!xyz', $staff->refresh()->password))->toBeTrue();
})->with([
    'mismatch' => [['password' => 'NewPassw0rd!xyz', 'password_confirmation' => 'other']],
    'weak' => [['password' => 'abc', 'password_confirmation' => 'abc']],
]);

test('reset password ends only the target sessions with the database driver', function (): void {
    config(['session.driver' => 'database']);
    $staff = User::factory()->staff()->create();
    $other = User::factory()->staff()->create();

    foreach ([[$staff, 's1'], [$staff, 's2'], [$other, 'o1']] as [$user, $id]) {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }

    app(ResetStaffPassword::class)->handle($this->owner, $staff, 'NewPassw0rd!xyz');

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['o1']);
});

test('reset password works with a non database session driver', function (): void {
    config(['session.driver' => 'array']);
    $staff = User::factory()->staff()->create();

    app(ResetStaffPassword::class)->handle($this->owner, $staff, 'NewPassw0rd!xyz');

    expect(Hash::check('NewPassw0rd!xyz', $staff->refresh()->password))->toBeTrue();
});

test('deactivate blocks login and activate restores it', function (): void {
    $staff = User::factory()->staff()->create(['password' => 'Passw0rd!xyzabc']);

    livewire(ListUsers::class)
        ->assertActionHidden(TestAction::make('activate')->table($staff))
        ->callAction(TestAction::make('deactivate')->table($staff))
        ->assertActionHidden(TestAction::make('deactivate')->table($staff))
        ->assertActionVisible(TestAction::make('activate')->table($staff));

    expect($staff->refresh()->is_active)->toBeFalse();

    Auth::logout();
    $this->post('/login', ['email' => $staff->email, 'password' => 'Passw0rd!xyzabc'])->assertSessionHasErrors();
    $this->assertGuest();

    $this->actingAs($this->owner);
    livewire(ListUsers::class)->callAction(TestAction::make('activate')->table($staff));
    expect($staff->refresh()->is_active)->toBeTrue();

    Auth::logout();
    $this->post('/login', ['email' => $staff->email, 'password' => 'Passw0rd!xyzabc']);
    $this->assertAuthenticatedAs($staff);
});

test('own record cannot be reset or deactivated', function (): void {
    livewire(ListUsers::class)
        ->assertActionHidden(TestAction::make('deactivate')->table($this->owner))
        ->assertActionHidden(TestAction::make('resetPassword')->table($this->owner));

    expect(fn () => app(ChangeUserActivation::class)->handle($this->owner, $this->owner, false))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ResetStaffPassword::class)->handle($this->owner, $this->owner, 'NewPassw0rd!xyz'))
        ->toThrow(AuthorizationException::class);

    expect($this->owner->refresh()->is_active)->toBeTrue();
});

test('forged call of a hidden action does not change state', function (): void {
    livewire(ListUsers::class)
        ->mountAction(TestAction::make('deactivate')->table($this->owner))
        ->callMountedAction();

    expect($this->owner->refresh()->is_active)->toBeTrue();
});

test('user policy abilities', function (): void {
    $staff = User::factory()->staff()->create();

    foreach (['resetPassword', 'deactivate', 'activate'] as $ability) {
        expect($this->owner->can($ability, $this->owner))->toBeFalse()
            ->and($this->owner->can($ability, $staff))->toBeTrue()
            ->and($staff->can($ability, $this->owner))->toBeFalse();
    }
});

test('only active owners reach the users pages', function (): void {
    $staff = User::factory()->staff()->create();
    $target = User::factory()->staff()->create();
    $paths = ['/admin/users', '/admin/users/create', "/admin/users/{$target->id}/edit"];

    auth()->logout();
    foreach ($paths as $path) {
        $this->get($path)->assertRedirect();
    }

    $this->actingAs($staff);
    expect(UserResource::canAccess())->toBeFalse();
    foreach ($paths as $path) {
        $status = $this->get($path)->getStatusCode();
        expect($status)->toBeIn([302, 403]);
    }

    $inactive = User::factory()->owner()->inactive()->create();
    $this->actingAs($inactive);
    foreach ($paths as $path) {
        expect($this->get($path)->getStatusCode())->toBeIn([302, 403]);
    }

    $this->actingAs($this->owner);
    foreach ($paths as $path) {
        $this->get($path)->assertOk();
    }
});

test('activity log records changes without credentials', function (): void {
    livewire(CreateUser::class)
        ->fillForm([
            'name' => 'Logged',
            'email' => 'logged@example.com',
            'password' => 'Str0ng-Passw0rd!x',
            'password_confirmation' => 'Str0ng-Passw0rd!x',
        ])
        ->call('create');

    $user = User::where('email', 'logged@example.com')->firstOrFail();

    $created = userActivities($user, 'created');
    expect($created)->toHaveCount(1)
        ->and($created->first()->causer_id)->toBe($this->owner->id);

    livewire(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['name' => 'Renamed'])
        ->call('save');

    $updated = userActivities($user, 'updated');
    expect($updated)->toHaveCount(1)
        ->and($updated->first()->attribute_changes['attributes'])->toBe(['name' => 'Renamed'])
        ->and($updated->first()->attribute_changes['old'])->toBe(['name' => 'Logged']);

    $user->refresh();
    app(ChangeUserActivation::class)->handle($this->owner, $user, false);
    expect(userActivities($user, 'updated'))->toHaveCount(2);

    app(ResetStaffPassword::class)->handle($this->owner, $user, 'NewPassw0rd!xyz');

    $reset = userActivities($user, 'password_reset');
    expect($reset)->toHaveCount(1)
        ->and($reset->first()->causer_id)->toBe($this->owner->id)
        ->and(userActivities($user, 'updated'))->toHaveCount(2);

    $serialized = Activity::all()->map(fn ($a) => json_encode([$a->attribute_changes, $a->properties]))->implode('');
    expect($serialized)->not->toContain('password')->not->toContain('remember_token');
});

test('login does not create extra activity entries', function (): void {
    $staff = User::factory()->staff()->create(['password' => 'Passw0rd!xyzabc']);
    $before = userActivities($staff)->count();

    Auth::logout();
    $this->post('/login', ['email' => $staff->email, 'password' => 'Passw0rd!xyzabc', 'remember' => 'on']);

    expect(userActivities($staff)->count())->toBe($before);
});

test('list shows users and offers no delete', function (): void {
    $staff = User::factory()->staff()->create();

    livewire(ListUsers::class)
        ->assertCanSeeTableRecords([$this->owner, $staff])
        ->assertTableColumnStateSet('role', 'Staff', $staff)
        ->assertTableColumnStateSet('is_active', true, $staff)
        ->assertActionDoesNotExist(TestAction::make('delete')->table($staff));

    expect(UserResource::canDelete($staff))->toBeFalse()
        ->and(UserResource::canDeleteAny())->toBeFalse()
        ->and(UserResource::canForceDelete($staff))->toBeFalse()
        ->and(UserResource::canForceDeleteAny())->toBeFalse();
});
