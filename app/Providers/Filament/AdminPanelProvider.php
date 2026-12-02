<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Enums\AdminNavigationGroup;
use App\Http\Middleware\AuthenticateAdminPanel;
use App\Http\Middleware\EnsureUserIsActive;
use App\Support\ShopContext;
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
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        $currency = fn (): string => ShopContext::currency();

        Table::configureUsing(fn (Table $table): Table => $table->defaultCurrency($currency));
        Schema::configureUsing(fn (Schema $schema): Schema => $schema->defaultCurrency($currency));

        FilamentTimezone::set(fn (): string => ShopContext::timezone());
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName(fn (): string => ShopContext::name())
            ->brandLogo(fn (): View => view('filament.brand', ['name' => ShopContext::name()]))
            ->brandLogoHeight('2rem')
            ->favicon(fn (): string => asset('favicon.svg'))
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
            // Exact shades come from resources/css/theme/tokens.css; these close matches keep Filament's text-contrast choices right.
            ->colors([
                'primary' => Color::Blue,
                'gray' => Color::Slate,
                'danger' => Color::Rose,
                'success' => Color::Green,
                'warning' => Color::Amber,
                'info' => Color::Sky,
            ])
            ->font('Alan Sans')
            ->monoFont('DM Mono')
            ->viteTheme('resources/css/filament/admin/theme.css')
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
}
