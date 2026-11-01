<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Schemas;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

final class UserForm
{
    use PasswordValidationRules;
    use ProfileValidationRules;

    public static function configure(Schema $schema): Schema
    {
        $rules = new self;

        return $schema->components([
            TextInput::make('name')
                ->required()
                ->rules($rules->nameRules())
                ->maxLength(255),
            TextInput::make('email')
                ->email()
                ->required()
                ->maxLength(255)
                ->unique(table: User::class, column: 'email', ignoreRecord: true),
            ...($schema->getOperation() === 'create' ? self::passwordFields() : []),
        ]);
    }

    /**
     * Password and confirmation inputs, shared with the reset password action.
     *
     * @return array<int, TextInput>
     */
    public static function passwordFields(): array
    {
        $rules = new self;

        return [
            TextInput::make('password')
                ->password()
                ->revealable()
                ->required()
                ->rules($rules->passwordRules()),
            TextInput::make('password_confirmation')
                ->label('Confirm password')
                ->password()
                ->revealable()
                ->required()
                ->dehydrated(false),
        ];
    }
}
