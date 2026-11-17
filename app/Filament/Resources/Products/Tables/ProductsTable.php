<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Tables;

use App\Filament\Resources\Products\Actions\AdjustStockAction;
use App\Filament\Resources\Products\Actions\ArchiveProductsBulkAction;
use App\Filament\Resources\Products\Actions\ReceiveStockAction;
use App\Filament\Resources\Products\Actions\RemoveProductAction;
use App\Filament\Resources\Products\Actions\RestoreProductAction;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Support\LowStockAlert;
use App\Support\ShopContext;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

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
                    ->searchable()
                    ->sortable(),
                TextColumn::make('category.name')
                    ->label('Category'),
                TextColumn::make('purchase_price')
                    ->label('Purchase price')
                    ->money(fn (): string => ShopContext::currency())
                    ->visibleFrom('md'),
                TextColumn::make('selling_price')
                    ->label('Selling price')
                    ->money(fn (): string => ShopContext::currency())
                    ->sortable(),
                TextColumn::make('quantity')
                    ->numeric()
                    ->badge()
                    ->color(fn (Product $record): ?string => self::quantityColor($record))
                    ->sortable(),
            ])
            ->filters([
                TrashedFilter::make()
                    ->label('Archived')
                    ->placeholder('Active products')
                    ->trueLabel('With archived products')
                    ->falseLabel('Only archived products')
                    ->indicateUsing(function (array $state): array {
                        $value = $state['value'] ?? null;

                        if ($value === null || $value === '') {
                            return [];
                        }

                        return [Indicator::make(self::isOnlyArchived($value) ? 'Only archived products' : 'With archived products')];
                    }),
                SelectFilter::make('category')
                    ->label('Category')
                    ->options(fn (): array => Category::pathOptions())
                    ->searchable()
                    ->excludeWhenResolvingRecord()
                    ->indicateUsing(function (array $state): array {
                        $value = $state['value'] ?? null;

                        if (! is_scalar($value) || blank($value)) {
                            return [];
                        }

                        $label = Category::pathOptions()[(int) $value] ?? null;

                        return $label === null ? [] : [Indicator::make('Category: '.$label)];
                    })
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if (! is_scalar($value) || ! is_numeric($value)) {
                            return $query;
                        }

                        $category = Category::query()->find((int) $value);

                        return $category === null ? $query : $query->whereIn('category_id', $category->selfAndDescendantIds());
                    }),
                Filter::make('stock')
                    ->label('Stock')
                    ->schema([
                        Checkbox::make('low')->label('Low stock'),
                        Checkbox::make('out')->label('Out of stock'),
                    ])
                    ->excludeWhenResolvingRecord()
                    ->query(fn (Builder $query, array $data): Builder => LowStockAlert::constrain(
                        $query,
                        (bool) ($data['low'] ?? false),
                        (bool) ($data['out'] ?? false),
                    ))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        ($data['low'] ?? false) ? Indicator::make('Low stock')->removeField('low') : null,
                        ($data['out'] ?? false) ? Indicator::make('Out of stock')->removeField('out') : null,
                    ]))),
            ])
            ->persistFiltersInSession()
            ->recordActions([
                EditAction::make()
                    ->hidden(fn (Product $record): bool => $record->trashed()),
                ReceiveStockAction::make(),
                AdjustStockAction::make(),
                RestoreProductAction::make(),
                RemoveProductAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ArchiveProductsBulkAction::make()
                        ->hidden(fn (ListProducts $livewire): bool => self::isOnlyArchived($livewire->tableFilters['trashed']['value'] ?? null)),
                ]),
            ]);
    }

    private static function isOnlyArchived(mixed $value): bool
    {
        return $value === false || $value === 0 || $value === '0';
    }

    private static function quantityColor(Product $record): ?string
    {
        if ($record->trashed()) {
            return 'gray';
        }

        if ($record->isOutOfStock()) {
            return 'danger';
        }

        try {
            return $record->isLowStock() ? 'warning' : null;
        } catch (MissingSettings|QueryException) {
            return null;
        }
    }
}
