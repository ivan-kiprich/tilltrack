<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Filament\Pages\ReceiveStock;
use App\Models\Product;
use Filament\Actions\Action;

/**
 * Opens the Receive stock page with the record pre-selected. Reusable wherever a Product record is in scope.
 */
final class ReceiveStockAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'receiveStock';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Receive stock')
            ->icon('heroicon-o-arrow-down-tray')
            ->url(fn (Product $record): string => ReceiveStock::getUrl(['product' => $record->id]))
            ->visible(fn (Product $record): bool => ! $record->trashed() && ReceiveStock::canAccess());
    }
}
