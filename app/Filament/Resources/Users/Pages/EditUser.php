<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Actions\ActivateUserAction;
use App\Filament\Resources\Users\Actions\DeactivateUserAction;
use App\Filament\Resources\Users\Actions\ResetPasswordAction;
use App\Filament\Resources\Users\UserResource;
use Filament\Resources\Pages\EditRecord;

final class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ResetPasswordAction::make(),
            DeactivateUserAction::make(),
            ActivateUserAction::make(),
        ];
    }
}
