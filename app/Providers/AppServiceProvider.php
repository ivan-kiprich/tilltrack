<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\StockReceipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureMorphMap();
        $this->configureGates();
    }

    /**
     * Define application-wide abilities.
     *
     * spatie/laravel-permission's Gate::before would grant `viewSalesReports` to any user holding a permission of that name, bypassing the is_active check, so no permission with that name must be created.
     */
    protected function configureGates(): void
    {
        Gate::define('viewSalesReports', fn (User $user): bool => $user->isActiveOwner());
    }

    /**
     * Enforce stable morph aliases for polymorphic relations.
     *
     * Later phases must append their aliases here.
     */
    protected function configureMorphMap(): void
    {
        Relation::enforceMorphMap([
            'user' => User::class,
            'product' => Product::class,
            'category' => Category::class,
            'stock_receipt' => StockReceipt::class,
            'sale' => Sale::class,
            'sale_refund' => SaleRefund::class,
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
