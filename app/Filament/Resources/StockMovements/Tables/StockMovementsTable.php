<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockMovements\Tables;

use App\Enums\StockMovementType;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Support\ShopContext;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

/**
 * Read-only movement table shared by the global resource and the product relation manager.
 */
final class StockMovementsTable
{
    /**
     * Eager-load everything the columns need so rendering never runs per-row queries.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withEagerLoads(Builder $query): Builder
    {
        return $query->with(['product', 'user'])->with([
            'reference' => fn (Relation $morph): Relation => $morph instanceof MorphTo ? $morph->morphWith([
                'stock_receipt' => [],
                'sale' => [],
                'sale_refund' => [],
            ]) : $morph,
        ]);
    }

    public static function configure(Table $table, bool $forProduct = false): Table
    {
        $columns = [
            TextColumn::make('created_at')
                ->label('Date')
                ->dateTime()
                ->sortable(),
            TextColumn::make('product.name')
                ->label('Product')
                ->formatStateUsing(fn (string $state, StockMovement $record): string => $record->product->trashed() ? $state.' (archived)' : $state)
                ->wrap()
                ->visible(! $forProduct),
            TextColumn::make('type')
                ->badge(),
            TextColumn::make('quantity_change')
                ->label('Change')
                ->formatStateUsing(fn (int $state): string => $state > 0 ? '+'.number_format($state) : number_format($state))
                ->color(fn (int $state): string => match (true) {
                    $state > 0 => 'success',
                    $state < 0 => 'danger',
                    default => 'gray',
                })
                ->alignEnd(),
            TextColumn::make('quantity_before')
                ->label('Before')
                ->state(fn (StockMovement $record): int => $record->quantity_after - $record->quantity_change)
                ->numeric()
                ->alignEnd()
                ->toggleable()
                ->visibleFrom('md'),
            TextColumn::make('quantity_after')
                ->label('After')
                ->numeric()
                ->alignEnd(),
            TextColumn::make('user.name')
                ->label('User')
                ->placeholder('System'),
            TextColumn::make('reason')
                ->badge()
                ->placeholder('-'),
            TextColumn::make('note')
                ->state(fn (StockMovement $record): ?string => self::noteFor($record))
                ->limit(40)
                ->tooltip(fn (StockMovement $record): ?string => self::noteFor($record))
                ->wrap()
                ->placeholder('-'),
            TextColumn::make('reference')
                ->state(fn (StockMovement $record): ?string => self::referenceLabel($record))
                ->url(fn (StockMovement $record): ?string => self::referenceUrl($record))
                ->placeholder('-'),
        ];

        $filters = [];

        if (! $forProduct) {
            $filters[] = SelectFilter::make('product_id')
                ->label('Product')
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => Product::withTrashed()
                    ->with('category')
                    ->where(function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%')
                            ->orWhere('sku', 'like', '%'.$search.'%');
                    })
                    ->orderBy('name')
                    ->limit(50)
                    ->get()
                    ->mapWithKeys(fn (Product $product): array => [$product->getKey() => self::productLabel($product)])
                    ->all())
                ->getOptionLabelUsing(function (mixed $value): ?string {
                    $product = Product::withTrashed()->with('category')->find($value);

                    return $product instanceof Product ? self::productLabel($product) : null;
                });
        }

        $filters[] = SelectFilter::make('type')
            ->options(StockMovementType::class)
            ->multiple();
        $filters[] = self::dateRangeFilter();

        return $table
            ->columns($columns)
            ->filters($filters)
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByDesc('stock_movements.id'))
            ->persistFiltersInSession()
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    private static function dateRangeFilter(): Filter
    {
        return Filter::make('created_at')
            ->schema([
                DatePicker::make('from')->label('From'),
                DatePicker::make('until')->label('Until'),
            ])
            ->columns(2)
            ->query(function (Builder $query, array $data): Builder {
                [$from, $until] = self::orderedBounds($data['from'] ?? null, $data['until'] ?? null);
                $timezone = ShopContext::timezone();

                return $query
                    ->when($from, fn (Builder $query, string $day): Builder => $query->where('stock_movements.created_at', '>=', Carbon::parse($day, $timezone)->startOfDay()->utc()))
                    ->when($until, fn (Builder $query, string $day): Builder => $query->where('stock_movements.created_at', '<=', Carbon::parse($day, $timezone)->endOfDay()->utc()));
            })
            ->indicateUsing(function (array $data): array {
                [$from, $until] = self::orderedBounds($data['from'] ?? null, $data['until'] ?? null);
                $indicators = [];

                if ($from !== null) {
                    $indicators[] = 'From '.Carbon::parse($from)->toFormattedDateString();
                }

                if ($until !== null) {
                    $indicators[] = 'Until '.Carbon::parse($until)->toFormattedDateString();
                }

                return $indicators;
            });
    }

    /**
     * Swap the bounds when the range was entered backwards.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function orderedBounds(mixed $from, mixed $until): array
    {
        $from = is_string($from) && $from !== '' ? $from : null;
        $until = is_string($until) && $until !== '' ? $until : null;

        if ($from !== null && $until !== null && $from > $until) {
            return [$until, $from];
        }

        return [$from, $until];
    }

    private static function productLabel(Product $product): string
    {
        $details = array_filter([$product->sku, $product->category->name]);

        return $product->name.($details === [] ? '' : ' ('.implode(' / ', $details).')').($product->trashed() ? ' (archived)' : '');
    }

    private static function noteFor(StockMovement $movement): ?string
    {
        if ($movement->note !== null && $movement->note !== '') {
            return $movement->note;
        }

        if ($movement->type === StockMovementType::StockIn && $movement->reference instanceof StockReceipt) {
            return $movement->reference->note;
        }

        return null;
    }

    /**
     * Plain-text label of the source document (linked to the sale view where one exists).
     */
    private static function referenceLabel(StockMovement $movement): ?string
    {
        if ($movement->reference_type === null) {
            return null;
        }

        $reference = $movement->reference;

        return match (true) {
            $reference instanceof Sale => 'Sale #'.$reference->getKey(),
            $reference instanceof SaleRefund => 'Refund on sale #'.$reference->sale_id,
            $reference instanceof StockReceipt => 'Receipt #'.$reference->getKey(),
            default => '(deleted)',
        };
    }

    /**
     * Sale view URL for sale and refund references; receipts and missing references have none.
     */
    private static function referenceUrl(StockMovement $movement): ?string
    {
        $reference = $movement->reference_type === null ? null : $movement->reference;

        return match (true) {
            $reference instanceof Sale => SaleResource::getUrl('view', ['record' => $reference]),
            $reference instanceof SaleRefund => SaleResource::getUrl('view', ['record' => $reference->sale_id]),
            default => null,
        };
    }
}
