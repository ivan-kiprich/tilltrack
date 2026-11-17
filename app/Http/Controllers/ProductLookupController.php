<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ProductLookupRequest;
use App\Http\Resources\ProductLookupResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final class ProductLookupController
{
    private const int PER_PAGE = 25;

    public function index(ProductLookupRequest $request): Response
    {
        $search = $request->search();
        $category = $request->category();
        $globalThreshold = self::globalLowStockThreshold();

        $products = Product::query()
            ->with('category:id,name')
            ->when($search !== null, function (Builder $query) use ($search): void {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower((string) $search));

                $query->whereRaw("lower(name) like ? escape '!'", ['%'.$escaped.'%']);
            })
            ->when($category !== null, function (Builder $query) use ($category): void {
                $query->whereIn('category_id', $category?->selfAndDescendantIds() ?? []);
            })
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

    private static function globalLowStockThreshold(): ?int
    {
        try {
            return Product::globalLowStockThreshold();
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }
}
