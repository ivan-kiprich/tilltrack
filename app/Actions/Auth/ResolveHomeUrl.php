<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;

final class ResolveHomeUrl
{
    /**
     * Resolve the role-based home path for the given user (owner wins; everyone else is staff).
     */
    public function __invoke(?User $user): string
    {
        if ($user?->isOwner() === true) {
            return '/admin';
        }

        return route('sales.create', absolute: false);
    }
}
