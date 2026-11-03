<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Schemas;

use App\Models\Category;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

final class CategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required()
                ->maxLength(100)
                ->dehydrateStateUsing(fn (?string $state): string => mb_trim((string) $state))
                ->rules([
                    fn (?Category $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $exists = Category::query()
                            ->whereRaw('lower(name) = ?', [mb_strtolower(mb_trim((string) $value))])
                            ->when($record?->exists === true, fn (Builder $query): Builder => $query->whereKeyNot($record?->getKey()))
                            ->exists();

                        if ($exists) {
                            $fail('A category with this name already exists.');
                        }
                    },
                ]),
            Select::make('parent_id')
                ->label('Parent category')
                ->placeholder('No parent (top level)')
                ->options(fn (?Category $record): array => Category::parentOptionsFor($record))
                ->searchable()
                ->nullable()
                ->rules(['nullable', 'integer', 'exists:categories,id']),
        ]);
    }
}
