<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Actions;

use App\Actions\Users\ResetStaffPassword;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

final class ResetPasswordAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'resetPassword';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Reset password')
            ->icon('heroicon-o-key')
            ->authorize('resetPassword')
            ->modalHeading('Reset password')
            ->schema(UserForm::passwordFields())
            ->action(function (User $record, array $data): void {
                /** @var User $actor */
                $actor = Auth::user();

                app(ResetStaffPassword::class)->handle($actor, $record, (string) $data['password']);

                Notification::make()->title('Password reset')->success()->send();
            });
    }
}
