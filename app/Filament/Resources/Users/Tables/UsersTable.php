<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Tables;

use App\Enums\Role;
use App\Filament\Resources\Users\Actions\ActivateUserAction;
use App\Filament\Resources\Users\Actions\DeactivateUserAction;
use App\Filament\Resources\Users\Actions\ResetPasswordAction;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

final class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('role')
                    ->label('Role')
                    ->badge()
                    ->getStateUsing(function (User $record): ?string {
                        $name = $record->roles->first()?->name;

                        return $name === null ? null : (Role::tryFrom($name)?->label() ?? $name);
                    }),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
                ResetPasswordAction::make(),
                DeactivateUserAction::make(),
                ActivateUserAction::make(),
            ]);
    }
}
