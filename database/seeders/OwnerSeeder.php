<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\Support\ReportsToConsole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the first Owner from `config('app.owner')` (OWNER_NAME, OWNER_EMAIL, OWNER_PASSWORD).
 *
 * Production-safe: an existing user is never modified, missing or incomplete configuration is
 * skipped with a warning (an error in production), and the password is never printed.
 * In production the password must satisfy `Password::defaults()`.
 */
final class OwnerSeeder extends Seeder
{
    use ReportsToConsole;

    public function run(): void
    {
        $name = $this->configString('name');
        $email = $this->configString('email');
        $password = config('app.owner.password');

        $email = $email === null ? null : Str::lower(trim($email));
        $name = $name === null ? null : trim($name);

        if ($name === null || $name === '' || $email === null || $email === '' || ! is_string($password) || $password === '') {
            $this->report('Owner not created: OWNER_NAME, OWNER_EMAIL and OWNER_PASSWORD must all be set.');

            return;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->report('Owner not created: OWNER_EMAIL is not a valid email address.');

            return;
        }

        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            if ($existing->hasRole(Role::Owner->value)) {
                $this->info('Owner already exists; left untouched.');
            } else {
                $this->warn('A user with the OWNER_EMAIL exists but is not an owner; left untouched.');
            }

            return;
        }

        if (app()->isProduction()) {
            $validator = Validator::make(['password' => $password], ['password' => Password::defaults()]);

            if ($validator->fails()) {
                $this->error('Owner not created: OWNER_PASSWORD is too weak. '.implode(' ', $validator->errors()->all()));

                return;
            }
        }

        SpatieRole::findOrCreate(Role::Owner->value, 'web');

        $owner = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'is_active' => true,
        ]);
        $owner->forceFill(['email_verified_at' => now()])->save();
        $owner->syncRoles([Role::Owner->value]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info('Owner created: '.$email);
    }

    private function configString(string $key): ?string
    {
        $value = config('app.owner.'.$key);

        return is_string($value) ? $value : null;
    }

    private function report(string $message): void
    {
        if (app()->isProduction()) {
            $this->error($message);

            return;
        }

        $this->warn($message);
    }
}
