<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sales\Schemas;

use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\SaleItem;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Read-only sale details: header, lines, totals, void info and refund history.
 */
final class SaleInfolist
{
    /**
     * Eager-load the detail relations so the query count does not grow with lines or refunds.
     */
    public static function loadDetails(Sale $sale): Sale
    {
        return $sale->load([
            'voidedBy',
            'items' => fn (HasMany $query) => $query->orderBy('id'),
            'items.product',
            'refunds' => fn (HasMany $query) => $query->orderBy('refunded_at')->orderBy('id'),
            'refunds.user',
            'refunds.items' => fn (HasMany $query) => $query->orderBy('id'),
            'refunds.items.saleItem',
        ]);
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Sale')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                    ->schema([
                        TextEntry::make('number')->label('Number')->placeholder('-'),
                        TextEntry::make('sold_at')->label('Sold at')->dateTime(),
                        TextEntry::make('recordedBy.name')->label('Recorded by')->placeholder('-'),
                        TextEntry::make('status')->badge(),
                    ]),
                Section::make('Items')
                    ->schema([self::items()]),
                Section::make('Totals')
                    ->columns(['default' => 2, 'lg' => 5])
                    ->schema([
                        TextEntry::make('total_amount')->label('Total')->money(),
                        TextEntry::make('total_cost')->label('Cost')->money(),
                        TextEntry::make('refunded_amount')
                            ->label('Refunded')
                            ->money()
                            ->visible(fn (Sale $record): bool => $record->refunds->isNotEmpty()),
                        TextEntry::make('refunded_cost')
                            ->label('Refunded cost')
                            ->money()
                            ->visible(fn (Sale $record): bool => $record->refunds->isNotEmpty()),
                        TextEntry::make('profit')
                            ->label('Profit')
                            ->money()
                            ->color(fn (string $state): ?string => self::isNegative($state) ? 'danger' : null),
                    ]),
                Section::make('Void')
                    ->description('Voided sales are excluded from sales figures.')
                    ->columns(['default' => 1, 'sm' => 3])
                    ->visible(fn (Sale $record): bool => $record->status === SaleStatus::Voided)
                    ->schema([
                        TextEntry::make('voided_at')->label('Voided at')->dateTime()->placeholder('-'),
                        TextEntry::make('voidedBy.name')->label('Voided by')->placeholder('Unknown user'),
                        TextEntry::make('void_reason')->label('Reason')->placeholder('-'),
                    ]),
                Section::make('Refunds')
                    ->visible(fn (Sale $record): bool => $record->refunds->isNotEmpty())
                    ->schema([self::refunds()]),
            ]);
    }

    private static function items(): RepeatableEntry
    {
        return RepeatableEntry::make('items')
            ->hiddenLabel()
            ->placeholder('No items')
            ->table([
                TableColumn::make('Product'),
                TableColumn::make('Qty')->alignment(Alignment::End),
                TableColumn::make('Unit price')->alignment(Alignment::End),
                TableColumn::make('Unit cost')->alignment(Alignment::End),
                TableColumn::make('Line total')->alignment(Alignment::End),
                TableColumn::make('Line profit')->alignment(Alignment::End),
                TableColumn::make('Refunded')->alignment(Alignment::End),
            ])
            ->schema([
                TextEntry::make('product_name')
                    ->formatStateUsing(fn (string $state, SaleItem $record): string => $record->product->trashed() ? $state.' (archived)' : $state),
                TextEntry::make('quantity')->numeric(),
                TextEntry::make('unit_price')->money(),
                TextEntry::make('unit_cost')->money(),
                TextEntry::make('line_total')->money(),
                TextEntry::make('line_profit')
                    ->money()
                    ->color(fn (string $state): ?string => self::isNegative($state) ? 'danger' : null),
                TextEntry::make('refunded_quantity')
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? (string) $state : '-'),
            ]);
    }

    private static function refunds(): RepeatableEntry
    {
        return RepeatableEntry::make('refunds')
            ->hiddenLabel()
            ->columns(['default' => 1, 'sm' => 4])
            ->schema([
                TextEntry::make('refunded_at')->label('Refunded at')->dateTime(),
                TextEntry::make('user.name')->label('By')->placeholder('-'),
                TextEntry::make('amount')->label('Amount')->money(),
                TextEntry::make('cost_amount')->label('Refunded cost')->money(),
                TextEntry::make('reason')->label('Reason')->columnSpanFull(),
                RepeatableEntry::make('items')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->table([
                        TableColumn::make('Product'),
                        TableColumn::make('Qty')->alignment(Alignment::End),
                        TableColumn::make('Amount')->alignment(Alignment::End),
                        TableColumn::make('Returned to stock')->alignment(Alignment::Center),
                    ])
                    ->schema([
                        TextEntry::make('saleItem.product_name'),
                        TextEntry::make('quantity')->numeric(),
                        TextEntry::make('amount')->money(),
                        IconEntry::make('returned_to_stock')->boolean(),
                    ]),
            ]);
    }

    private static function isNegative(string $state): bool
    {
        return str_starts_with($state, '-');
    }
}
