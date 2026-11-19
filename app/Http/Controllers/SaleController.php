<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Sale;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class SaleController
{
    public function create(): Response
    {
        Gate::authorize('create', Sale::class);

        return Inertia::render('sales/create', [
            'idempotencyKey' => (string) Str::uuid(),
            'categories' => Category::treeForPicker(),
        ]);
    }
}
