<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\DownloadFailedProductImportController;
use App\Http\Controllers\DashboardRedirectController;
use App\Http\Controllers\ProductLookupController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth'])->group(function (): void {
    Route::get('dashboard', DashboardRedirectController::class)->name('dashboard');

    // Placeholder: Phase 5.3 replaces this in place (same URI and route name).
    Route::get('products', [ProductLookupController::class, 'index'])->name('products.index');

    Route::inertia('sales/new', 'sales/create')->name('sales.create');
});

Route::get('downloads/product-import-failures/{file}', DownloadFailedProductImportController::class)
    ->middleware(['auth', 'signed'])
    ->whereUuid('file')
    ->name('admin.products.import-failures');

require __DIR__.'/settings.php';
