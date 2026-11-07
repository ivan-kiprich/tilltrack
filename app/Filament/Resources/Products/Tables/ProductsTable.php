<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Tables;

use App\Filament\Resources\Products\Actions\ArchiveProductsBulkAction;
use App\Filament\Resources\Products\Actions\RemoveProductAction;
use App\Filament\Resources\Products\Actions\RestoreProductAction;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Support\ShopContext;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('category'))
            ->recordUrl(fn (Product $record): ?string => $record->trashed() ? null : ProductResource::getUrl('edit', ['record' => $record]))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->sortable(),
                TextColumn::make('category.name')
                    ->label('Category'),
                TextColumn::make('selling_price')
                    ->label('Selling price')
                    ->money(fn (): string => ShopContext::currency())
                    ->sortable(),
                TextColumn::make('quantity')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                TrashedFilter::make()->label('Archived'),
            ])
            ->recordActions([
                EditAction::make()
                    ->hidden(fn (Product $record): bool => $record->trashed()),
                RestoreProductAction::make(),
                RemoveProductAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ArchiveProductsBulkAction::make()
                        ->hidden(fn (ListProducts $livewire): bool => (string) ($livewire->tableFilters['trashed']['value'] ?? '') === '0'),
                ]),
            ]);
    }
}
