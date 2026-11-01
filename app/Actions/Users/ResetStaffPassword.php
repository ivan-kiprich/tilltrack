<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class ResetStaffPassword
{
    /**
     * Set a new password for the target user and end their sessions.
     */
    public function handle(User $actor, User $target, string $password): void
    {
        Gate::forUser($actor)->authorize('resetPassword', $target);

        DB::transaction(function () use ($actor, $target, $password): void {
            $target->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();

            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))
                    ->where('user_id', $target->getKey())
                    ->delete();
            }

            activity('users')
                ->performedOn($target)
                ->causedBy($actor)
                ->event('password_reset')
                ->log('password_reset');
        });
    }
}
