<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Actions;

use App\Actions\Categories\DeleteCategory;
use App\Models\Category;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

final class DeleteCategoryAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'deleteCategory';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->action(function (Category $record): void {
                /** @var User $actor */
                $actor = Auth::user();

                $reason = app(DeleteCategory::class)->handle($actor, $record);

                if ($reason !== null) {
                    Notification::make()->title('Category cannot be deleted')->body($reason)->danger()->send();

                    return;
                }

                Notification::make()->title('Category deleted')->success()->send();
            });
    }
}
