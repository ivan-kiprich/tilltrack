<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\DateRangePreset;
use App\Services\SalesReport;
use App\Support\Money;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Owner-only dashboard table: the 10 best-selling products of a period.
 *
 * Shows cost-derived profit, so it must stay Owner-gated (canView(), mount() and the records closure).
 */
final class TopProductsWidget extends TableWidget
{
    /** Fixed by spec; never derived from client state. */
    private const int LIMIT = 10;

    private const DateRangePreset DEFAULT_PERIOD = DateRangePreset::Last7Days;

    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return Gate::allows('viewSalesReports');
    }

    /**
     * The only widget-level check on the lazy-load request, which skips hydrate hooks. Do not remove.
     */
    public function mount(): void
    {
        abort_unless(self::canView(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Top-selling products')
            ->records(fn (?array $filters): Collection => $this->topProducts($filters))
            ->columns([
                TextColumn::make('name')->label('Product')->wrap(),
                TextColumn::make('quantity')->label('Qty')->numeric()->alignEnd(),
                TextColumn::make('revenue')->label('Revenue')->money()->alignEnd(),
                TextColumn::make('profit')
                    ->label('Profit')
                    ->money()
                    ->alignEnd()
                    ->color(fn (string $state): ?string => Money::toCents($state) < 0 ? 'danger' : null),
            ])
            ->filters([
                SelectFilter::make('period')
                    ->label('Period')
                    ->options([
                        DateRangePreset::Today->value => DateRangePreset::Today->label(),
                        DateRangePreset::Last7Days->value => DateRangePreset::Last7Days->label(),
                        DateRangePreset::ThisMonth->value => DateRangePreset::ThisMonth->label(),
                    ])
                    ->default(self::DEFAULT_PERIOD->value)
                    ->selectablePlaceholder(false)
                    ->resetState(['value' => self::DEFAULT_PERIOD->value]),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->paginated(false)
            ->poll('60s')
            ->emptyStateHeading('No sales in this period')
            ->emptyStateIcon(Heroicon::OutlinedChartBar);
    }

    /**
     * @param  array<string, mixed>|null  $filters
     * @return Collection<int, array{product_id: int, name: string, quantity: int, revenue: string, profit: string}>
     */
    private function topProducts(?array $filters): Collection
    {
        abort_unless(self::canView(), 403);

        $period = ShopPeriod::periodForPreset(self::period($filters), CarbonImmutable::now());

        return collect(app(SalesReport::class)->topProducts($period, self::LIMIT))->keyBy('product_id');
    }

    /**
     * Closed resolver: anything but the three offered periods falls back to the default.
     */
    private static function period(mixed $filters): DateRangePreset
    {
        $value = is_array($filters) && is_array($filters['period'] ?? null) ? ($filters['period']['value'] ?? null) : null;
        $preset = is_string($value) ? DateRangePreset::tryFrom($value) : null;

        return match ($preset) {
            DateRangePreset::Today, DateRangePreset::Last7Days, DateRangePreset::ThisMonth => $preset,
            default => self::DEFAULT_PERIOD,
        };
    }
}
