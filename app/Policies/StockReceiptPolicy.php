<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StockReceipt;
use App\Models\User;

final class StockReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOwner();
    }

    public function view(User $user, StockReceipt $stockReceipt): bool
    {
        return $user->isOwner();
    }

    public function create(User $user): bool
    {
        return $user->isOwner();
    }

    public function update(User $user, StockReceipt $stockReceipt): bool
    {
        return $user->isOwner();
    }

    public function delete(User $user, StockReceipt $stockReceipt): bool
    {
        return $user->isOwner();
    }

    public function restore(User $user, StockReceipt $stockReceipt): bool
    {
        return $user->isOwner();
    }

    public function forceDelete(User $user, StockReceipt $stockReceipt): bool
    {
        return $user->isOwner();
    }
}
