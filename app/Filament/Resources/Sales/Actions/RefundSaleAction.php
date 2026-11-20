<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sales\Actions;

use App\Actions\Sales\RefundSale;
use App\Exceptions\SaleNotRefundableException;
use App\Filament\Resources\Sales\Schemas\SaleInfolist;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Owner-only modal to refund returned units of a sale; all rules live in the RefundSale action.
 *
 * The display cells are server-filled and never dehydrated; the line id and quantity are re-checked by RefundSale.
 */
final class RefundSaleAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'refund';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Refund')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->authorize('refund')
            ->requiresConfirmation()
            ->visible(fn (mixed $record): bool => $record instanceof Sale
                && $record->isRefundable()
                && $record->items->contains(fn (SaleItem $item): bool => $item->refundableQuantity() > 0))
            ->modalHeading(fn (mixed $record): string => 'Refund sale '.($record instanceof Sale ? $record->number : ''))
            ->modalDescription('Enter the quantity the customer returned for each line.')
            ->modalSubmitActionLabel('Refund')
            ->modalWidth(Width::FourExtraLarge)
            ->fillForm(fn (Sale $record): array => [
                'lines' => $record->items
                    ->filter(fn (SaleItem $item): bool => $item->refundableQuantity() > 0)
                    ->map(fn (SaleItem $item): array => [
                        'sale_item_id' => $item->id,
                        'product_name' => $item->product_name,
                        'sold' => $item->quantity,
                        'refunded' => $item->refunded_quantity,
                        'refundable' => $item->refundableQuantity(),
                        'quantity' => 0,
                    ])
                    ->values()
                    ->all(),
                'return_to_stock' => true,
                'reason' => null,
            ])
            ->schema([
                Repeater::make('lines')
                    ->hiddenLabel()
                    ->table([
                        TableColumn::make('Product'),
                        TableColumn::make('Sold'),
                        TableColumn::make('Refunded'),
                        TableColumn::make('Refundable'),
                        TableColumn::make('Return qty'),
                    ])
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->schema([
                        Hidden::make('sale_item_id')->required()->rules(['bail', 'integer'])->distinct(),
                        TextInput::make('product_name')->disabled()->dehydrated(false),
                        TextInput::make('sold')->disabled()->dehydrated(false),
                        TextInput::make('refunded')->disabled()->dehydrated(false),
                        TextInput::make('refundable')->disabled()->dehydrated(false),
                        TextInput::make('quantity')
                            ->required()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(function (Get $get, Sale $record): int {
                                $item = $record->items->firstWhere('id', (int) $get('sale_item_id'));

                                return $item instanceof SaleItem ? $item->refundableQuantity() : 0;
                            }),
                    ]),
                Toggle::make('return_to_stock')
                    ->label('Return to stock')
                    ->helperText('Turn off for defective items.')
                    ->default(true),
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->string()
                    ->maxLength(RefundSale::MAX_REASON_LENGTH)
                    ->rows(2),
            ])
            ->action(function (array $data, Sale $record, Action $action): void {
                /** @var User $actor */
                $actor = Auth::user();

                $quantities = [];

                foreach ((array) ($data['lines'] ?? []) as $line) {
                    $quantities[(int) ($line['sale_item_id'] ?? 0)] = (int) ($line['quantity'] ?? 0);
                }

                try {
                    $refund = app(RefundSale::class)->handle(
                        $actor,
                        $record,
                        $quantities,
                        (string) ($data['reason'] ?? ''),
                        (bool) ($data['return_to_stock'] ?? true),
                    );
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(self::formErrors($exception, $action));
                } catch (SaleNotRefundableException $exception) {
                    SaleInfolist::loadDetails($record->refresh());

                    Notification::make()
                        ->title('Sale cannot be refunded')
                        ->body(e($exception->getMessage()))
                        ->danger()
                        ->send();

                    return;
                }

                SaleInfolist::loadDetails($record);

                Notification::make()
                    ->title('Sale refunded')
                    ->body('Refunded '.$refund->amount.' on sale '.$record->number.'.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Map action-level error keys onto the mounted modal form fields.
     *
     * @return array<string, list<string>|string>
     */
    private static function formErrors(ValidationException $exception, Action $action): array
    {
        $prefix = 'mountedActions.'.$action->getNestingIndex().'.data.';

        $itemKeys = [];

        foreach ((array) ($action->getRawData()['lines'] ?? []) as $key => $line) {
            if (is_array($line) && isset($line['sale_item_id']) && is_scalar($line['sale_item_id'])) {
                $itemKeys[(int) $line['sale_item_id']] = $key;
            }
        }

        $errors = [];

        foreach ($exception->errors() as $key => $messages) {
            if (preg_match('/^lines\.(\d+)$/', $key, $matches) === 1) {
                $key = isset($itemKeys[(int) $matches[1]])
                    ? 'lines.'.$itemKeys[(int) $matches[1]].'.quantity'
                    : 'lines';
            }

            $errors[$prefix.$key] = $messages;
        }

        return $errors;
    }
}
