<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Sale;
use App\Models\User;

/**
 * Sales are immutable except through the dedicated `void` (6.3) and `refund` (6.4) abilities.
 */
final class SalePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOwner();
    }

    public function view(User $user, Sale $sale): bool
    {
        return $user->isOwner() || ($user->isStaff() && $sale->user_id === $user->id);
    }

    public function create(User $user): bool
    {
        return $user->isOwner() || $user->isStaff();
    }

    public function void(User $user, Sale $sale): bool
    {
        return $user->isOwner();
    }

    public function refund(User $user, Sale $sale): bool
    {
        return $user->isOwner();
    }

    public function update(User $user, Sale $sale): bool
    {
        return false;
    }

    public function delete(User $user, Sale $sale): bool
    {
        return false;
    }

    public function restore(User $user, Sale $sale): bool
    {
        return false;
    }

    public function forceDelete(User $user, Sale $sale): bool
    {
        return false;
    }
}
