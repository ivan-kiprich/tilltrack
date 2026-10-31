<?php

declare(strict_types=1);

use App\Http\Controllers\DashboardRedirectController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth'])->group(function (): void {
    Route::get('dashboard', DashboardRedirectController::class)->name('dashboard');

    // Placeholder: Phase 5.3 replaces this in place (same URI and route name).
    Route::inertia('sales/new', 'sales/create')->name('sales.create');
});

require __DIR__.'/settings.php';
