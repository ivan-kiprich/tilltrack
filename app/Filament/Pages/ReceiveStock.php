<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Stock\ReceiveStock as ReceiveStockAction;
use App\Enums\AdminNavigationGroup;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use App\Support\ShopContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Owner page for recording a delivery of one or more products.
 *
 * @property-read Schema $form
 */
final class ReceiveStock extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Inventory;

    protected static ?string $navigationLabel = 'Receive stock';

    protected static ?string $title = 'Receive stock';

    protected static ?string $slug = 'receive-stock';

    /** Maximum number of products returned by one product search. */
    private const int SEARCH_LIMIT = 50;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /** Product to pre-select on the first line, from `?product={id}`. */
    #[Url]
    public ?int $product = null;

    /** One-time key of the currently opened form; a repeated save with it never changes stock twice. */
    #[Locked]
    public string $idempotencyKey = '';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && $user->isOwner()
            && $user->is_active
            && Gate::forUser($user)->allows('create', StockReceipt::class);
    }

    public function mount(): void
    {
        $this->idempotencyKey = (string) Str::uuid();

        $this->fillForm($this->requestedProductId());
    }

    public function form(Schema $schema): Schema
    {
        $currency = ShopContext::currency();

        return $schema
            ->statePath('data')
            ->columns(['default' => 1, 'md' => 2])
            ->components([
                Select::make('category_filter')
                    ->label('Filter products by category')
                    ->helperText('Only narrows the product search. Subcategories are included.')
                    ->options(fn (): array => Category::pathOptions())
                    ->searchable()
                    ->live()
                    ->dehydrated(false)
                    ->columnSpanFull(),
                Repeater::make('lines')
                    ->label('Products')
                    ->schema([
                        Select::make('product_id')
                            ->label('Product')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => self::productSearchResults($search, $get('../../category_filter')))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => self::productLabel($value))
                            ->required()
                            ->distinct()
                            ->rules(['integer', Rule::exists('products', 'id')->whereNull('deleted_at')])
                            ->validationMessages([
                                'exists' => 'The selected product is archived or no longer exists.',
                            ]),
                        TextInput::make('quantity')
                            ->label('Quantity')
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(ReceiveStockAction::MAX_LINE_QUANTITY),
                        TextInput::make('purchase_price')
                            ->label('New purchase price')
                            ->prefix($currency)
                            ->nullable()
                            ->helperText('Leave empty to keep the current price.')
                            ->rules(['nullable', 'numeric', 'min:0', 'max:'.ReceiveStockAction::MAX_PRICE, 'decimal:0,2', 'regex:'.ReceiveStockAction::PRICE_PATTERN]),
                    ])
                    ->columns(['default' => 1, 'md' => 3])
                    ->minItems(1)
                    ->required()
                    ->defaultItems(1)
                    ->addActionLabel('Add product')
                    ->reorderable(false)
                    ->columnSpanFull(),
                TextInput::make('note')
                    ->label('Note')
                    ->placeholder('For example, supplier or invoice number')
                    ->maxLength(ReceiveStockAction::MAX_NOTE_LENGTH)
                    ->nullable(),
                DateTimePicker::make('received_at')
                    ->label('Received at')
                    ->required()
                    ->maxDate(fn (): CarbonInterface => now())
                    ->seconds(false),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([$this->getReceiveFormAction()])
                        ->alignment($this->getFormActionsAlignment())
                        ->key('form-actions'),
                ]),
        ]);
    }

    public function getReceiveFormAction(): Action
    {
        return Action::make('receive')
            ->label('Receive stock')
            ->submit('save')
            ->keyBindings(['mod+s']);
    }

    public function save(): void
    {
        /** @var User $actor */
        $actor = Auth::user();

        /** @var list<int|string> $itemKeys The repeater item keys, in the order the dehydrated list follows. */
        $itemKeys = array_keys($this->data['lines'] ?? []);

        $state = $this->form->getState();

        /** @var list<array<string, mixed>> $items */
        $items = $state['lines'] ?? [];

        $lines = array_map(fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
            'purchase_price' => filled($item['purchase_price'] ?? null) ? mb_trim((string) $item['purchase_price']) : null,
        ], $items);

        try {
            $receipt = app(ReceiveStockAction::class)->handle(
                $actor,
                $lines,
                isset($state['note']) ? (string) $state['note'] : null,
                filled($state['received_at'] ?? null) ? CarbonImmutable::parse((string) $state['received_at']) : null,
                $this->idempotencyKey,
            );
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(self::formErrors($exception, $itemKeys));
        }

        if ($receipt->wasRecentlyCreated) {
            Notification::make()
                ->title('Stock received')
                ->body(count($lines).' '.Str::plural('product', count($lines)).' updated.')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title('This receipt was already saved')
                ->body('Stock was not changed again.')
                ->info()
                ->send();
        }

        $this->idempotencyKey = (string) Str::uuid();
        $this->product = null;
        $this->fillForm(null);

        $this->dispatch('refresh-sidebar');
    }

    private function fillForm(?int $productId): void
    {
        $this->form->fill([
            'lines' => [
                ['product_id' => $productId, 'quantity' => null, 'purchase_price' => null],
            ],
            'note' => null,
            'received_at' => now()->toDateTimeString(),
        ]);
    }

    /**
     * Resolve the `?product=` pre-selection; archived or missing products are not pre-selected.
     */
    private function requestedProductId(): ?int
    {
        if ($this->product === null) {
            return null;
        }

        $exists = Product::query()->whereKey($this->product)->exists();

        if (! $exists) {
            Notification::make()
                ->title('Product not pre-selected')
                ->body('The requested product is archived or no longer exists. Choose a product below.')
                ->warning()
                ->send();

            return null;
        }

        return $this->product;
    }

    /**
     * Active products whose name contains the search term, optionally limited to a category subtree.
     *
     * @return array<int, string>
     */
    private static function productSearchResults(string $search, mixed $categoryId): array
    {
        $query = Product::query()->select(['id', 'name', 'category_id']);

        $term = mb_trim($search);

        if ($term !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
            $query->whereRaw("name like ? escape '!'", ['%'.$escaped.'%']);
        }

        if (is_scalar($categoryId) && is_numeric($categoryId)) {
            $category = Category::query()->find((int) $categoryId);

            if ($category !== null) {
                $query->whereIn('category_id', $category->selfAndDescendantIds());
            }
        }

        $paths = Category::pathOptions();

        return $query->orderBy('name')
            ->limit(self::SEARCH_LIMIT)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::formatLabel($product, $paths)])
            ->all();
    }

    private static function productLabel(mixed $value): ?string
    {
        if (! is_scalar($value) || ! is_numeric($value)) {
            return null;
        }

        $product = Product::withTrashed()->find((int) $value);

        if ($product === null) {
            return null;
        }

        $label = self::formatLabel($product, Category::pathOptions());

        return $product->trashed() ? $label.' [archived]' : $label;
    }

    /**
     * @param  array<int, string>  $paths
     */
    private static function formatLabel(Product $product, array $paths): string
    {
        $path = $paths[$product->category_id] ?? null;

        return $path === null ? $product->name : $product->name.' ('.$path.')';
    }

    /**
     * Map action error keys (`lines.N.field`) to form state paths (`data.lines.{itemKey}.field`).
     *
     * @param  list<int|string>  $itemKeys
     * @return array<string, list<string>>
     */
    private static function formErrors(ValidationException $exception, array $itemKeys): array
    {
        $errors = [];

        foreach ($exception->errors() as $key => $messages) {
            if (preg_match('/^lines\.(\d+)\.(.+)$/', $key, $matches) === 1 && isset($itemKeys[(int) $matches[1]])) {
                $key = 'lines.'.$itemKeys[(int) $matches[1]].'.'.$matches[2];
            }

            $errors['data.'.$key] = array_values($messages);
        }

        return $errors;
    }
}
