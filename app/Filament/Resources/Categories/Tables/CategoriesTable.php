<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Tables;

use App\Filament\Resources\Categories\Actions\DeleteCategoryAction;
use App\Models\Category;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use WeakMap;

final class CategoriesTable
{
    /**
     * Per-render memo of the tree statistics, keyed by the table instance.
     *
     * @var WeakMap<Table, array{counts: array<int, int>, levels: array<int, int>}>|null
     */
    private static ?WeakMap $memo = null;

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('parent'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('parent.name')
                    ->label('Parent')
                    ->placeholder('-'),
                TextColumn::make('level')
                    ->getStateUsing(fn (Category $record, TextColumn $column): int => self::stats($column->getTable())['levels'][$record->id] ?? 1),
                TextColumn::make('products_count')
                    ->label('Products')
                    ->getStateUsing(fn (Category $record, TextColumn $column): int => self::stats($column->getTable())['counts'][$record->id] ?? 0),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteCategoryAction::make(),
            ]);
    }

    /**
     * @return array{counts: array<int, int>, levels: array<int, int>}
     */
    private static function stats(Table $table): array
    {
        self::$memo ??= new WeakMap;

        return self::$memo[$table] ??= [
            'counts' => Category::rolledUpActiveProductCounts(),
            'levels' => Category::levelsById(),
        ];
    }
}
