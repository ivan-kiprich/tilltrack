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
        return $schema->components(self::fields());
    }

    /**
     * The category fields, reusable inside other forms (e.g. the product create-option modal).
     *
     * The injected $record is only treated as a category when it is one, because
     * a host form may inject a different model (e.g. the Product being edited).
     *
     * @return array<int, TextInput|Select>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(100)
                ->dehydrateStateUsing(fn (?string $state): string => mb_trim((string) $state))
                ->rules([
                    fn (mixed $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $category = $record instanceof Category && $record->exists ? $record : null;

                        $exists = Category::query()
                            ->whereRaw('lower(name) = ?', [mb_strtolower(mb_trim((string) $value))])
                            ->when($category !== null, fn (Builder $query): Builder => $query->whereKeyNot($category?->getKey()))
                            ->exists();

                        if ($exists) {
                            $fail('A category with this name already exists.');
                        }
                    },
                ]),
            Select::make('parent_id')
                ->label('Parent category')
                ->placeholder('No parent (top level)')
                ->options(fn (mixed $record): array => Category::parentOptionsFor($record instanceof Category ? $record : null))
                ->searchable()
                ->nullable()
                ->rules(['nullable', 'integer', 'exists:categories,id']),
        ];
    }
}
