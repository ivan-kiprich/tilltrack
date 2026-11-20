<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sales\Actions;

use App\Actions\Sales\VoidSale;
use App\Enums\SaleStatus;
use App\Exceptions\SaleNotVoidableException;
use App\Filament\Resources\Sales\Schemas\SaleInfolist;
use App\Models\Sale;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Owner-only modal to void a completed sale with a mandatory reason; all rules live in the VoidSale action.
 */
final class VoidSaleAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'void';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Void sale')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->authorize('void')
            ->requiresConfirmation()
            ->visible(fn (mixed $record): bool => $record instanceof Sale && $record->status === SaleStatus::Completed)
            ->modalHeading(fn (mixed $record): string => 'Void sale '.($record instanceof Sale ? $record->number : ''))
            ->modalDescription('Stock will be returned. This cannot be undone.')
            ->modalSubmitActionLabel('Void sale')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->string()
                    ->maxLength(VoidSale::MAX_REASON_LENGTH)
                    ->rows(2),
            ])
            ->action(function (array $data, Sale $record, Action $action): void {
                /** @var User $actor */
                $actor = Auth::user();

                try {
                    app(VoidSale::class)->handle($actor, $record, (string) ($data['reason'] ?? ''));
                } catch (ValidationException $exception) {
                    $prefix = 'mountedActions.'.$action->getNestingIndex().'.data.';

                    throw ValidationException::withMessages(
                        collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [$prefix.$key => $messages])->all(),
                    );
                } catch (SaleNotVoidableException $exception) {
                    SaleInfolist::loadDetails($record->refresh());

                    Notification::make()
                        ->title('Sale cannot be voided')
                        ->body(e($exception->getMessage()))
                        ->danger()
                        ->send();

                    return;
                }

                SaleInfolist::loadDetails($record);

                Notification::make()
                    ->title('Sale voided')
                    ->body('Sale '.$record->number.' was voided and its stock was returned.')
                    ->success()
                    ->send();
            });
    }
}
