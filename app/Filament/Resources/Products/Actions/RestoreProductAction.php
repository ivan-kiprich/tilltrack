<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Actions\Products\RestoreProduct;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

final class RestoreProductAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'restoreProduct';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Restore')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->authorize('restore')
            ->visible(fn (Product $record): bool => $record->trashed())
            ->requiresConfirmation()
            ->modalHeading('Restore product')
            ->action(function (Product $record, Component $livewire): void {
                /** @var User $actor */
                $actor = Auth::user();

                $reason = app(RestoreProduct::class)->handle($actor, $record);

                if ($reason !== null) {
                    Notification::make()->title('Product cannot be restored')->body($reason)->danger()->send();

                    return;
                }

                $livewire->dispatch('refresh-sidebar');

                Notification::make()->title('Product restored')->success()->send();
            });
    }
}
