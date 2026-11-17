<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Schemas;

use App\Actions\Categories\SaveCategory;
use App\Actions\Products\SaveProduct;
use App\Filament\Pages\ReceiveStock;
use App\Filament\Resources\Categories\Schemas\CategoryForm;
use App\Filament\Resources\Products\Actions\AdjustStockAction;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\Money;
use App\Support\ShopContext;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

final class ProductForm
{
    public const int MAX_INITIAL_QUANTITY = SaveProduct::MAX_INITIAL_QUANTITY;

    public static function configure(Schema $schema): Schema
    {
        $currency = ShopContext::currency();

        return $schema->components([
            Select::make('category_id')
                ->label('Category')
                ->options(fn (): array => Category::pathOptions())
                ->searchable()
                ->required()
                ->rules(['integer', 'exists:categories,id'])
                ->live()
                ->createOptionForm(CategoryForm::fields())
                ->actionSchemaModel(Category::class)
                ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => Gate::allows('create', Category::class)))
                ->createOptionUsing(function (array $data): int {
                    /** @var User $actor */
                    $actor = Auth::user();

                    if (Gate::forUser($actor)->denies('create', Category::class)) {
                        throw new AuthorizationException;
                    }

                    $category = app(SaveCategory::class)->handle($actor, null, [
                        'name' => (string) $data['name'],
                        'parent_id' => isset($data['parent_id']) ? (int) $data['parent_id'] : null,
                    ]);

                    return $category->id;
                }),
            TextInput::make('name')
                ->required()
                ->maxLength(150)
                ->dehydrateStateUsing(fn (mixed $state): string => is_string($state) ? mb_trim($state) : '')
                ->rules([
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && mb_trim($value) === '') {
                            $fail('The name field is required.');
                        }
                    },
                    fn (Get $get, mixed $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                        $categoryId = $get('category_id');

                        if (! is_string($value) || ! is_numeric($categoryId)) {
                            return;
                        }

                        $ignoreId = $record instanceof Product && $record->exists ? $record->id : null;

                        if (Product::isNameTakenInCategory($value, (int) $categoryId, $ignoreId)) {
                            $fail('A product with this name already exists in this category.');
                        }
                    },
                ]),
            TextInput::make('sku')
                ->label('SKU')
                ->maxLength(64)
                ->nullable()
                ->unique(table: 'products', column: 'sku', ignoreRecord: true)
                ->dehydrateStateUsing(fn (mixed $state): ?string => is_string($state) && mb_trim($state) !== '' ? mb_trim($state) : null),
            TextInput::make('purchase_price')
                ->label('Purchase price')
                ->prefix($currency)
                ->required()
                ->rules(['numeric', 'min:0', 'max:99999999.99', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/D'])
                ->live(onBlur: true),
            TextInput::make('selling_price')
                ->label('Selling price')
                ->prefix($currency)
                ->required()
                ->rules(['numeric', 'min:0', 'max:99999999.99', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/D'])
                ->live(onBlur: true)
                ->helperText(function (Get $get): ?string {
                    $selling = self::centsOrNull($get('selling_price'));
                    $purchase = self::centsOrNull($get('purchase_price'));

                    if ($selling !== null && $purchase !== null && $selling < $purchase) {
                        return 'Warning: the selling price is below the purchase price.';
                    }

                    return null;
                }),
            TextInput::make('low_stock_threshold')
                ->label('Low stock threshold')
                ->helperText('Leave empty to use the shop-wide threshold.')
                ->integer()
                ->minValue(0)
                ->maxValue(65535)
                ->nullable()
                ->dehydrateStateUsing(fn (mixed $state): ?int => $state === null || $state === '' ? null : (int) $state),
            TextInput::make('initial_quantity')
                ->label('Initial quantity')
                ->required()
                ->default(0)
                ->integer()
                ->minValue(0)
                ->maxValue(self::MAX_INITIAL_QUANTITY)
                ->visibleOn('create'),
            TextInput::make('quantity_display')
                ->label('Quantity in stock')
                ->helperText('Changes through stock receipts or stock adjustments.')
                ->hintActions([
                    Action::make('receiveStock')
                        ->label('Receive stock')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->url(fn (mixed $record): ?string => $record instanceof Product ? ReceiveStock::getUrl(['product' => $record->id]) : null)
                        ->visible(fn (mixed $record): bool => $record instanceof Product && ! $record->trashed() && ReceiveStock::canAccess()),
                    AdjustStockAction::make(),
                ])
                ->disabled()
                ->dehydrated(false)
                ->formatStateUsing(fn (mixed $record): ?int => $record instanceof Product ? $record->quantity : null)
                ->visibleOn('edit'),
        ]);
    }

    /**
     * Parse a price field state to cents, or null when it is not a well-formed amount.
     */
    private static function centsOrNull(mixed $state): ?int
    {
        if (is_int($state) || is_float($state)) {
            $state = (string) $state;
        }

        if (! is_string($state) || preg_match('/^\d{1,15}(\.\d{1,2})?$/D', $state) !== 1) {
            return null;
        }

        return Money::toCents($state);
    }
}
