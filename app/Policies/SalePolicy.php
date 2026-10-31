<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Sale;
use App\Models\User;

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

    public function update(User $user, Sale $sale): bool
    {
        return $user->isOwner();
    }

    public function delete(User $user, Sale $sale): bool
    {
        return $user->isOwner();
    }

    public function restore(User $user, Sale $sale): bool
    {
        return $user->isOwner();
    }

    public function forceDelete(User $user, Sale $sale): bool
    {
        return $user->isOwner();
    }
}
