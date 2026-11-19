<?php

declare(strict_types=1);

namespace App\Filament\Resources\Sales\Tables;

use App\Enums\DateRangePreset;
use App\Enums\SaleStatus;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only sales history table with a shop-timezone date filter and an all-pages summary.
 */
final class SalesTable
{
    /**
     * Eager-load everything the columns need so rendering never runs per-row queries.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function withEagerLoads(Builder $query): Builder
    {
        return $query->with(['recordedBy', 'refunds'])->withSum('items', 'quantity');
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')
                    ->label('Number')
                    ->placeholder('-')
                    ->summarize(
                        Summarizer::make('count')
                            ->label('Sales')
                            ->using(fn (?QueryBuilder $query): int => $query === null ? 0 : self::countable($query)->count())
                    ),
                TextColumn::make('sold_at')
                    ->label('Sold at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('recordedBy.name')
                    ->label('Recorded by')
                    ->visibleFrom('md'),
                TextColumn::make('items_sum_quantity')
                    ->label('Items')
                    ->state(fn (Sale $record): int => (int) ($record->items_sum_quantity ?? 0))
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('total_amount')
                    ->label('Total')
                    ->money()
                    ->alignEnd()
                    ->summarize(
                        Summarizer::make('revenue')
                            ->label('Revenue')
                            ->using(fn (?QueryBuilder $query): string => $query === null ? '0.00' : Money::fromCents(self::revenueCents($query)))
                            ->money()
                    ),
                TextColumn::make('profit')
                    ->label('Profit')
                    ->state(fn (Sale $record): string => $record->profit)
                    ->money()
                    ->alignEnd()
                    ->summarize(
                        Summarizer::make('profit')
                            ->label('Profit')
                            ->using(fn (?QueryBuilder $query): string => $query === null ? '0.00' : Money::fromCents(self::profitCents($query)))
                            ->money()
                    ),
                TextColumn::make('status')
                    ->badge(),
            ])
            ->filters([
                self::dateFilter(),
                SelectFilter::make('status')
                    ->options(SaleStatus::class)
                    ->multiple(),
                SelectFilter::make('user_id')
                    ->label('Recorded by')
                    ->searchable()
                    ->options(fn (): array => self::userOptions()),
            ])
            ->recordUrl(fn (Sale $record): string => SaleResource::getUrl('view', ['record' => $record]))
            ->defaultSort('sold_at', 'desc')
            ->summaries(pageCondition: false)
            ->persistFiltersInSession()
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    private static function dateFilter(): Filter
    {
        return Filter::make('sold_at')
            ->label('Date')
            ->schema([
                Select::make('preset')
                    ->label('Period')
                    ->options(DateRangePreset::class)
                    ->live(),
                DatePicker::make('from')
                    ->label('From')
                    ->visible(fn (Get $get): bool => self::preset($get('preset')) === DateRangePreset::Custom),
                DatePicker::make('until')
                    ->label('Until')
                    ->visible(fn (Get $get): bool => self::preset($get('preset')) === DateRangePreset::Custom),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $preset = self::preset($data['preset'] ?? null);

                if ($preset === null) {
                    return $query;
                }

                [$start, $end] = $preset === DateRangePreset::Custom
                    ? ShopPeriod::forDays($data['from'] ?? null, $data['until'] ?? null)
                    : ShopPeriod::forPreset($preset);

                return $query
                    ->when($start, fn (Builder $query, CarbonImmutable $start): Builder => $query->where('sales.sold_at', '>=', $start))
                    ->when($end, fn (Builder $query, CarbonImmutable $end): Builder => $query->where('sales.sold_at', '<', $end));
            })
            ->indicateUsing(function (array $data): array {
                $preset = self::preset($data['preset'] ?? null);

                if ($preset === null) {
                    return [];
                }

                if ($preset !== DateRangePreset::Custom) {
                    return ['Date: '.$preset->label()];
                }

                [$from, $until] = ShopPeriod::orderedDays($data['from'] ?? null, $data['until'] ?? null);
                $indicators = [];

                if ($from !== null) {
                    $indicators[] = 'From '.CarbonImmutable::parse($from)->format('M j, Y');
                }

                if ($until !== null) {
                    $indicators[] = 'Until '.CarbonImmutable::parse($until)->format('M j, Y');
                }

                return $indicators;
            });
    }

    private static function preset(mixed $value): ?DateRangePreset
    {
        if ($value instanceof DateRangePreset) {
            return $value;
        }

        return is_string($value) ? DateRangePreset::tryFrom($value) : null;
    }

    /**
     * Users that recorded at least one sale, deactivated ones included.
     *
     * @return array<int, string>
     */
    private static function userOptions(): array
    {
        return User::query()
            ->whereHas('sales')
            ->with('roles')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(function (User $user): array {
                $role = $user->roles->first()?->name;
                $roleLabel = match ($role) {
                    'owner' => 'Owner',
                    'staff' => 'Staff',
                    default => 'No role',
                };

                return [$user->getKey() => $user->name.' ('.$roleLabel.($user->is_active ? '' : ', inactive').')'];
            })
            ->all();
    }

    private static function countable(QueryBuilder $query): QueryBuilder
    {
        return $query->where('sales.status', '!=', SaleStatus::Voided->value);
    }

    /**
     * Non-voided sales joined with their pre-aggregated refund totals (one row per sale).
     */
    private static function countableWithRefunds(QueryBuilder $query): QueryBuilder
    {
        return self::countable($query)->leftJoinSub(
            DB::table('sale_refunds')
                ->selectRaw('sale_id, SUM(ROUND(amount * 100)) AS amount_cents, SUM(ROUND(cost_amount * 100)) AS cost_cents')
                ->groupBy('sale_id'),
            'refund_totals',
            'refund_totals.sale_id',
            '=',
            'sales.id',
        );
    }

    private static function revenueCents(QueryBuilder $query): int
    {
        $value = self::countableWithRefunds($query)
            ->selectRaw('COALESCE(SUM(ROUND(sales.total_amount * 100)), 0) - COALESCE(SUM(refund_totals.amount_cents), 0) AS aggregate')
            ->value('aggregate');

        return self::toCents($value);
    }

    private static function profitCents(QueryBuilder $query): int
    {
        $value = self::countableWithRefunds($query)
            ->selectRaw(
                '(COALESCE(SUM(ROUND(sales.total_amount * 100)), 0) - COALESCE(SUM(refund_totals.amount_cents), 0))'
                .' - (COALESCE(SUM(ROUND(sales.total_cost * 100)), 0) - COALESCE(SUM(refund_totals.cost_cents), 0)) AS aggregate'
            )
            ->value('aggregate');

        return self::toCents($value);
    }

    private static function toCents(mixed $value): int
    {
        return is_numeric($value) ? (int) round((float) $value) : 0;
    }
}
