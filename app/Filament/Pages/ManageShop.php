<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Settings\RecordShopSettingsChange;
use App\Enums\AdminNavigationGroup;
use App\Enums\Currency;
use App\Models\User;
use App\Settings\ShopSettings;
use BackedEnum;
use DateTimeZone;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\Rule;
use UnitEnum;

final class ManageShop extends SettingsPage
{
    protected static string $settings = ShopSettings::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Settings;

    protected static ?string $navigationLabel = 'Shop settings';

    protected static ?string $title = 'Shop settings';

    /**
     * Settings values captured before the save, used for the audit diff.
     *
     * @var array<string, mixed>
     */
    protected array $before = [];

    public static function canAccess(): bool
    {
        return self::currentUserIsActiveOwner();
    }

    public function canEdit(): bool
    {
        return self::currentUserIsActiveOwner();
    }

    public function form(Schema $schema): Schema
    {
        $timezones = DateTimeZone::listIdentifiers();

        return $schema->components([
            TextInput::make('shop_name')
                ->label('Shop name')
                ->helperText('Shown in the panel header and page titles.')
                ->required()
                ->maxLength(255)
                ->dehydrateStateUsing(fn (?string $state): string => trim((string) $state)),
            Select::make('currency')
                ->label('Currency')
                ->helperText('Default currency for prices and totals. Changing it does not convert existing amounts.')
                ->options(collect(Currency::cases())->mapWithKeys(fn (Currency $currency): array => [$currency->value => $currency->label()])->all())
                ->required()
                ->rule(Rule::enum(Currency::class)),
            Select::make('timezone')
                ->label('Timezone')
                ->helperText('Used to display dates and times. Data is always stored in UTC.')
                ->options(array_combine($timezones, $timezones))
                ->searchable()
                ->required()
                ->rule('timezone'),
            TextInput::make('low_stock_threshold')
                ->label('Low-stock threshold')
                ->helperText('Products at or below this quantity are flagged as low stock. 0 disables low-stock warnings.')
                ->required()
                ->numeric()
                ->integer()
                ->minValue(0)
                ->maxValue(65535),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['low_stock_threshold'] = (int) $data['low_stock_threshold'];

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->before = app(ShopSettings::class)->toArray();
    }

    protected function afterSave(): void
    {
        app(RecordShopSettingsChange::class)->handle(
            auth()->user(),
            $this->before,
            app(ShopSettings::class)->toArray(),
        );
    }

    private static function currentUserIsActiveOwner(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isActiveOwner();
    }
}
