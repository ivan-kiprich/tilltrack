<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Actions;

use App\Actions\Stock\AdjustStock;
use App\Enums\StockAdjustmentMode;
use App\Enums\StockAdjustmentReason;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Owner-only modal to correct a product's stock, by a signed change or a counted quantity.
 *
 * Reusable on table rows and as the edit-page hint action; all rules live in the AdjustStock action.
 */
final class AdjustStockAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'adjustStock';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Adjust stock')
            ->icon('heroicon-o-adjustments-horizontal')
            ->color('gray')
            ->visible(fn (mixed $record): bool => $record instanceof Product && ! $record->trashed() && Gate::allows('create', StockMovement::class))
            ->modalHeading('Adjust stock')
            ->modalDescription(fn (mixed $record): ?string => $record instanceof Product
                ? $record->name.': currently '.number_format($record->quantity).' in stock.'
                : null)
            ->modalSubmitActionLabel('Adjust')
            ->schema([
                Select::make('mode')
                    ->label('Adjustment type')
                    ->options(StockAdjustmentMode::class)
                    ->default(StockAdjustmentMode::ChangeBy)
                    ->required()
                    ->native(false)
                    ->live(),
                TextInput::make('amount')
                    ->label(fn (Get $get): string => self::isSetCount($get('mode')) ? 'Counted quantity' : 'Change (use - to remove)')
                    ->helperText(fn (Get $get): string => self::isSetCount($get('mode'))
                        ? 'The quantity you counted on the shelf. The change is worked out when you save.'
                        : 'Positive adds stock, negative removes it.')
                    ->required()
                    ->integer()
                    ->step(1)
                    ->inputMode('numeric')
                    ->minValue(fn (Get $get): ?int => self::isSetCount($get('mode')) ? 0 : null)
                    ->maxValue(fn (Get $get): ?int => self::isSetCount($get('mode')) ? AdjustStock::MAX_COUNT : null),
                Select::make('reason')
                    ->options(StockAdjustmentReason::class)
                    ->required()
                    ->native(false)
                    ->live(),
                Textarea::make('note')
                    ->maxLength(AdjustStock::MAX_NOTE_LENGTH)
                    ->rows(2)
                    ->required(fn (Get $get): bool => $get('reason') === StockAdjustmentReason::Other || $get('reason') === StockAdjustmentReason::Other->value),
            ])
            ->action(function (array $data, Product $record, Component $livewire, Action $action): void {
                /** @var User $actor */
                $actor = Auth::user();

                try {
                    $movement = app(AdjustStock::class)->handle(
                        $actor,
                        $record,
                        $data['mode'] instanceof StockAdjustmentMode ? $data['mode'] : StockAdjustmentMode::from($data['mode']),
                        (int) $data['amount'],
                        $data['reason'] instanceof StockAdjustmentReason ? $data['reason'] : StockAdjustmentReason::from($data['reason']),
                        isset($data['note']) ? (string) $data['note'] : null,
                    );
                } catch (ValidationException $exception) {
                    $prefix = 'mountedActions.'.$action->getNestingIndex().'.data.';

                    throw ValidationException::withMessages(
                        collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [$prefix.$key => $messages])->all(),
                    );
                }

                if ($livewire instanceof EditProduct) {
                    $livewire->data['quantity_display'] = $movement->quantity_after;
                }

                $livewire->dispatch('refresh-sidebar');
                $livewire->dispatch('stock-movements-change9d');

                Notification::make()
                    ->title('Stock adjusted')
                    ->body('New quantity: '.number_format($movement->quantity_after))
                    ->success()
                    ->send();
            });
    }

    private static function isSetCount(mixed $mode): bool
    {
        return $mode === StockAdjustmentMode::SetCount || $mode === StockAdjustmentMode::SetCount->value;
    }
}
