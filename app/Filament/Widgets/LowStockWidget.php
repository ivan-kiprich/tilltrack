<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Products\Actions\ReceiveStockAction;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Models\User;
use App\Support\LowStockAlert;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Owner-only dashboard table: the 10 lowest-stocked products that are low or out of stock.
 *
 * Shows no price, cost or profit data. The low-stock rule comes only from LowStockAlert.
 */
final class LowStockWidget extends TableWidget
{
    /** Fixed by spec; never derived from client state. */
    private const int LIMIT = 10;

    protected static ?int $sort = 3;

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isActiveOwner();
    }

    /**
     * The only widget-level check on the lazy-load request, which skips hydrate hooks. Do not remove.
     */
    public function mount(): void
    {
        abort_unless(self::canView(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Low stock')
            ->description(fn (): ?string => $this->thresholdUnavailableNotice())
            ->query(fn (): Builder => $this->lowStockQuery())
            ->columns([
                TextColumn::make('name')->label('Product')->wrap(),
                TextColumn::make('category.name')->label('Category')->placeholder('—')->visibleFrom('sm'),
                TextColumn::make('quantity')
                    ->label('Qty')
                    ->numeric()
                    ->badge()
                    ->color(fn (Product $record): string => $record->isOutOfStock() ? 'danger' : 'warning')
                    ->alignEnd(),
                TextColumn::make('threshold')
                    ->label('Threshold')
                    ->state(fn (Product $record): ?int => $record->low_stock_threshold ?? $this->globalThreshold())
                    ->placeholder('—')
                    ->numeric()
                    ->alignEnd(),
            ])
            ->recordActions([ReceiveStockAction::make()])
            ->headerActions([
                Action::make('viewAll')
                    ->label('View all')
                    ->link()
                    ->url(fn (): string => self::viewAllUrl())
                    ->visible(fn (): bool => ProductResource::canAccess()),
            ])
            ->paginated(false)
            ->poll('60s')
            ->emptyStateHeading(fn (): string => $this->globalThreshold() === null
                ? 'No out-of-stock products or products with their own threshold are low'
                : 'All products are above their low-stock threshold')
            ->emptyStateDescription(fn (): ?string => $this->thresholdUnavailableNotice())
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle);
    }

    /**
     * Product list with the Stock filter (low and out) applied, sorted like this widget.
     */
    public static function viewAllUrl(): string
    {
        return ProductResource::getUrl('index', [
            'filters' => ['stock' => ['low' => true, 'out' => true]],
            'sort' => 'quantity:asc',
        ]);
    }

    /**
     * @return Builder<Product>
     */
    private function lowStockQuery(): Builder
    {
        abort_unless(self::canView(), 403);

        return LowStockAlert::constrain(Product::query()
            ->select(['products.id', 'products.name', 'products.category_id', 'products.quantity', 'products.low_stock_threshold', 'products.deleted_at'])
            ->with('category:id,name'), low: true, out: true)
            ->orderBy('quantity')
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::LIMIT);
    }

    private function thresholdUnavailableNotice(): ?string
    {
        return $this->globalThreshold() === null
            ? 'The global low-stock threshold could not be read. Only out-of-stock products and products with their own threshold are checked.'
            : null;
    }

    /**
     * Read once per render so a missing settings table logs at most one warning.
     */
    private function globalThreshold(): ?int
    {
        return once(fn (): ?int => Product::globalLowStockThresholdOrNull());
    }
}
