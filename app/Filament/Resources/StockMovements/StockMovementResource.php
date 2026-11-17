<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements;

use App\Enums\AdminNavigationGroup;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\StockMovements\Tables\StockMovementsTable;
use App\Models\StockMovement;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Read-only audit list of every stock movement. Rows are written only by the stock actions.
 */
final class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Inventory;

    protected static ?string $modelLabel = 'stock movement';

    protected static ?string $pluralModelLabel = 'stock movements';

    protected static ?string $navigationLabel = 'Stock movements';

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return StockMovementsTable::configure($table);
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        return StockMovementsTable::withEagerLoads(parent::getEloquentQuery());
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockMovements::route('/'),
        ];
    }
}
