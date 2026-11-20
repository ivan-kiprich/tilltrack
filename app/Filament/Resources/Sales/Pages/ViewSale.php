<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sales\Pages;

use App\Filament\Resources\Sales\Actions\RefundSaleAction;
use App\Filament\Resources\Sales\Actions\VoidSaleAction;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Resources\Sales\Schemas\SaleInfolist;
use App\Models\Sale;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

final class ViewSale extends ViewRecord
{
    protected static string $resource = SaleResource::class;

    protected function getHeaderActions(): array
    {
        return [VoidSaleAction::make(), RefundSaleAction::make()];
    }

    /**
     * Livewire restores the record without the ordered eager loads, so reapply them on every round-trip.
     */
    public function hydrate(): void
    {
        parent::hydrate();

        if ($this->record instanceof Sale) {
            SaleInfolist::loadDetails($this->record);
        }
    }

    protected function resolveRecord(int|string $key): Model
    {
        $record = parent::resolveRecord($key);

        return $record instanceof Sale ? SaleInfolist::loadDetails($record) : $record;
    }
}
