<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Actions\Products\RemoveProduct;
use App\Enums\ProductRemovalOutcome;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

final class RemoveProductAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'removeProduct';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalHeading('Delete product')
            ->modalDescription('A product with no sales or stock history is permanently deleted, and any stock on hand is discarded. A product with history is archived instead and can be restored later.')
            ->action(function (Product $record, Component $livewire): void {
                /** @var User $actor */
                $actor = Auth::user();

                $result = app(RemoveProduct::class)->handle($actor, $record);

                if (! $result instanceof ProductRemovalOutcome) {
                    Notification::make()->title('Product cannot be deleted')->body($result)->danger()->send();

                    return;
                }

                $livewire->dispatch('refresh-sidebar');

                Notification::make()
                    ->title($result === ProductRemovalOutcome::Archived ? 'Product archived' : 'Product permanently deleted')
                    ->body($result === ProductRemovalOutcome::Archived ? 'It has sales or stock history, so it was archived instead of deleted.' : null)
                    ->success()
                    ->send();
            });
    }
}
