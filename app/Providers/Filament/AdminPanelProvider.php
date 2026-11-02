<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Enums\AdminNavigationGroup;
use App\Http\Middleware\AuthenticateAdminPanel;
use App\Http\Middleware\EnsureUserIsActive;
use App\Settings\ShopSettings;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final class AdminPanelProvider extends PanelProvider
{
    private const string FALLBACK_CURRENCY = 'USD';

    public function boot(): void
    {
        $currency = fn (): string => self::shopCurrency();

        Table::configureUsing(fn (Table $table): Table => $table->defaultCurrency($currency));
        Schema::configureUsing(fn (Schema $schema): Schema => $schema->defaultCurrency($currency));

        FilamentTimezone::set(fn (): string => self::shopTimezone());
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(fn (): string => self::shopName())
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::Full)
            ->navigationGroups(AdminNavigationGroup::class)
            ->navigationItems([
                NavigationItem::make('New Sale')
                    ->url(fn (): string => route('sales.create'))
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->group(AdminNavigationGroup::Sales)
                    ->sort(-1),
            ])
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action->url(fn (): string => route('profile.edit')),
                'logout' => fn (Action $action): Action => $action
                    ->url(fn (): string => route('logout'))
                    ->postToUrl(),
            ])
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): View => view('filament.hooks.new-sale-button'),
            )
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                EnsureUserIsActive::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                AuthenticateAdminPanel::class,
            ], isPersistent: true);
    }

    private static function shopName(): string
    {
        try {
            return app(ShopSettings::class)->shop_name;
        } catch (MissingSettings|QueryException) {
            return (string) config('app.name');
        }
    }

    private static function shopCurrency(): string
    {
        try {
            return app(ShopSettings::class)->currency;
        } catch (MissingSettings|QueryException) {
            return self::FALLBACK_CURRENCY;
        }
    }

    private static function shopTimezone(): string
    {
        try {
            $timezone = app(ShopSettings::class)->timezone;
        } catch (MissingSettings|QueryException) {
            return (string) config('app.timezone');
        }

        return in_array($timezone, DateTimeZone::listIdentifiers(), true)
            ? $timezone
            : (string) config('app.timezone');
    }
}
