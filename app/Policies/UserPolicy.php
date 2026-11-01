<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

final class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOwner();
    }

    public function view(User $user, User $model): bool
    {
        return $user->isOwner();
    }

    public function create(User $user): bool
    {
        return $user->isOwner();
    }

    public function update(User $user, User $model): bool
    {
        return $user->isOwner();
    }

    public function delete(User $user, User $model): bool
    {
        return $user->isOwner() && ! $model->is($user) && ! $model->sales()->exists();
    }

    public function restore(User $user, User $model): bool
    {
        return $user->isOwner();
    }

    public function forceDelete(User $user, User $model): bool
    {
        return $user->isOwner() && ! $model->is($user) && ! $model->sales()->exists();
    }

    public function resetPassword(User $user, User $model): bool
    {
        return $user->isOwner() && ! $model->is($user);
    }

    public function deactivate(User $user, User $model): bool
    {
        return $user->isOwner() && ! $model->is($user);
    }

    public function activate(User $user, User $model): bool
    {
        return $user->isOwner() && ! $model->is($user);
    }
}
