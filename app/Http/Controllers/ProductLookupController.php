<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ProductLookupRequest;
use App\Http\Resources\ProductLookupResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Inertia\Inertia;
use Inertia\Response;

final class ProductLookupController
{
    private const int PER_PAGE = 25;

    public function index(ProductLookupRequest $request): Response
    {
        $search = $request->search();
        $category = $request->category();
        $globalThreshold = Product::globalLowStockThresholdOrNull();

        $products = Product::query()
            ->with('category:id,name')
            ->when($search !== null, fn (Builder $query) => $query->matchingName($search))
            ->when($category !== null, fn (Builder $query) => $query->inCategoryTree($category))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $resources = ProductLookupResource::collection($products);
        $resources->collection->each(
            fn (ProductLookupResource $resource): ProductLookupResource => $resource->withGlobalLowStockThreshold($globalThreshold),
        );

        $categories = [];

        foreach (Category::pathOptions() as $id => $name) {
            $categories[] = ['id' => $id, 'name' => $name];
        }

        return Inertia::render('products/index', [
            'products' => $resources,
            'categories' => $categories,
            'filters' => [
                'search' => $search,
                'category' => $category?->id,
            ],
        ]);
    }
}
