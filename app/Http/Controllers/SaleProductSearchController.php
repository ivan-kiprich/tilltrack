<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SaleProductSearchRequest;
use App\Http\Resources\ProductLookupResource;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class SaleProductSearchController
{
    private const int LIMIT = 25;

    public function __invoke(SaleProductSearchRequest $request): AnonymousResourceCollection
    {
        $search = $request->search();
        $category = $request->category();
        $globalThreshold = Product::globalLowStockThresholdOrNull();

        $products = Product::query()
            ->where('quantity', '>', 0)
            ->with('category:id,name')
            ->when($search !== null, fn (Builder $query) => $query->matchingName($search))
            ->when($category !== null, fn (Builder $query) => $query->inCategoryTree($category))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        $resources = ProductLookupResource::collection($products);
        $resources->collection->each(
            fn (ProductLookupResource $resource): ProductLookupResource => $resource->withGlobalLowStockThreshold($globalThreshold),
        );

        return $resources;
    }
}
