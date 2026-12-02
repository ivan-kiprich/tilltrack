<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\DownloadFailedProductImportController;
use App\Http\Controllers\DashboardRedirectController;
use App\Http\Controllers\ProductLookupController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleProductSearchController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth'])->group(function (): void {
    Route::get('dashboard', DashboardRedirectController::class)->name('dashboard');

    Route::get('products', [ProductLookupController::class, 'index'])->name('products.index');

    Route::get('sales/new', [SaleController::class, 'create'])->name('sales.create');
    Route::get('sales/products', SaleProductSearchController::class)->name('sales.products');
    Route::post('sales', [SaleController::class, 'store'])->name('sales.store');
    Route::get('sales/{sale}/done', [SaleController::class, 'show'])->whereNumber('sale')->name('sales.show');
});

Route::get('downloads/product-import-failures/{file}', DownloadFailedProductImportController::class)
    ->middleware(['auth', 'signed'])
    ->whereUuid('file')
    ->name('admin.products.import-failures');

require __DIR__.'/settings.php';
