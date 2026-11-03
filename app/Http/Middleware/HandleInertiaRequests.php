<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Product;
use App\Support\ShopContext;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $isOwner = $user?->isOwner() ?? false;

        return [
            ...parent::share($request),
            'name' => fn (): string => ShopContext::name(),
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_owner' => $isOwner,
                ],
            ],
            'shop' => fn (): array => [
                'name' => ShopContext::name(),
                'currency' => ShopContext::currency(),
                'timezone' => ShopContext::timezone(),
            ],
            'lowStockCount' => fn (): ?int => $isOwner ? $this->lowStockCount() : null,
            'adminUrl' => fn (): ?string => $isOwner ? Filament::getPanel('admin')->getUrl() : null,
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * Count of active products that are low on stock or out of stock; null when settings are unavailable.
     */
    private function lowStockCount(): ?int
    {
        try {
            return Product::query()
                ->where(fn (Builder $query): Builder => $query
                    ->lowStock()
                    ->orWhere(fn (Builder $inner): Builder => $inner->outOfStock()))
                ->count();
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }
}
