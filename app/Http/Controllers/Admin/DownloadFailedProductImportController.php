<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Products\StoreFailedImportRows;
use App\Models\Product;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the failed-rows CSV of a product import through a temporary signed URL (Owner only).
 */
final class DownloadFailedProductImportController
{
    public function __invoke(string $file): StreamedResponse
    {
        Gate::authorize('import', Product::class);

        $path = StoreFailedImportRows::pathFor($file);
        $disk = Storage::disk(StoreFailedImportRows::DISK);

        abort_unless($disk->exists($path), 404);

        return $disk->download($path, 'product-import-failures.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
