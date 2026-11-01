<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class ChangeUserActivation
{
    /**
     * Activate or deactivate the target user.
     */
    public function handle(User $actor, User $target, bool $active): void
    {
        Gate::forUser($actor)->authorize($active ? 'activate' : 'deactivate', $target);

        $target->forceFill(['is_active' => $active])->save();
    }
}
