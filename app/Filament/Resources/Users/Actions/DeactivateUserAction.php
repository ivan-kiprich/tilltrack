<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Actions;

use App\Actions\Users\ChangeUserActivation;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

final class DeactivateUserAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'deactivate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Deactivate')
            ->icon('heroicon-o-no-symbol')
            ->authorize('deactivate')
            ->requiresConfirmation()
            ->visible(fn (User $record): bool => $record->is_active)
            ->action(function (User $record): void {
                /** @var User $actor */
                $actor = Auth::user();

                app(ChangeUserActivation::class)->handle($actor, $record, false);

                Notification::make()->title('User deactivated')->success()->send();
            });
    }
}
