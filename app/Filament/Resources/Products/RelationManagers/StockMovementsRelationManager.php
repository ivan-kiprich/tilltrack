<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Resources\StockMovements\Tables\StockMovementsTable;
use App\Models\StockMovement;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;

/**
 * Read-only movement history of a single product.
 */
final class StockMovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'stockMovements';

    protected static ?string $title = 'Stock movements';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('viewAny', StockMovement::class);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return StockMovementsTable::configure($table, forProduct: true)
            ->modifyQueryUsing(fn (Builder $query): Builder => StockMovementsTable::withEagerLoads($query)->orderByDesc('stock_movements.id'));
    }

    /**
     * Re-render after the adjust stock action changed the product's movements.
     */
    #[On('stock-movements-changed')]
    public function refreshMovements(): void
    {
        // The listener alone triggers a Livewire re-render of the table.
    }
}
