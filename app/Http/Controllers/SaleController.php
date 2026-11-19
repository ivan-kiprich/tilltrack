<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Sales\CompleteSale;
use App\Http\Requests\StoreSaleRequest;
use App\Http\Resources\SaleConfirmationResource;
use App\Models\Category;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class SaleController
{
    public function create(): Response
    {
        Gate::authorize('create', Sale::class);

        Inertia::encryptHistory();

        return Inertia::render('sales/create', [
            'idempotencyKey' => (string) Str::uuid(),
            'categories' => Category::treeForPicker(),
        ]);
    }

    public function store(StoreSaleRequest $request, CompleteSale $completeSale): RedirectResponse
    {
        $sale = $completeSale->handle($request->user(), $request->lines(), $request->idempotencyKey());

        Inertia::clearHistory();

        return to_route('sales.show', $sale);
    }

    public function show(Request $request, Sale $sale): Response
    {
        Gate::authorize('view', $sale);

        $sale->load(['items' => fn (HasMany $query) => $query->orderBy('id')]);

        if ($request->user()->isOwner()) {
            $sale->load('refunds');
        }

        return Inertia::render('sales/show', [
            'sale' => (new SaleConfirmationResource($sale))->resolve($request),
        ]);
    }
}
