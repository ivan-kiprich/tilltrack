<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Actions\Products\ArchiveProducts;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

final class ArchiveProductsBulkAction extends BulkAction
{
    public static function getDefaultName(): string
    {
        return 'archiveProducts';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Archive selected')
            ->icon('heroicon-o-archive-box')
            ->color('danger')
            ->authorize('deleteAny')
            ->requiresConfirmation()
            ->modalHeading('Archive selected products')
            ->modalDescription('The selected products are archived, never permanently deleted. Archived products can be restored later.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, Component $livewire): void {
                /** @var User $actor */
                $actor = Auth::user();

                /** @var Collection<int, Product> $records */
                $result = app(ArchiveProducts::class)->handle($actor, $records);

                $body = $result['skipped'] > 0 ? $result['skipped'].' already archived and skipped.' : null;

                $livewire->dispatch('refresh-sidebar');

                Notification::make()
                    ->title($result['archived'].' product(s) archived')
                    ->body($body)
                    ->success()
                    ->send();
            });
    }
}
