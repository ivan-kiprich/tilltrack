<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\DateRangePreset;
use App\Models\User;
use App\Services\SalesReport;
use App\Support\Money;
use App\Support\ShopContext;
use App\Support\ShopPeriod;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

/**
 * Owner-only dashboard cards: revenue, profit, sales and items sold today, each compared with all of yesterday.
 *
 * Shows cost-derived profit, so it must stay Owner-gated (canView() and mount()).
 */
final class TodaySummaryWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '60s';

    protected ?string $heading = 'Today';

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isOwner() && $user->is_active;
    }

    /**
     * The only widget-level check on the lazy-load request, which skips hydrate hooks. Do not remove.
     */
    public function mount(): void
    {
        abort_unless(self::canView(), 403);
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        abort_unless(self::canView(), 403);

        $report = app(SalesReport::class);
        $now = CarbonImmutable::now();
        $today = $report->summary(ShopPeriod::periodForPreset(DateRangePreset::Today, $now));
        $yesterday = $report->summary(ShopPeriod::periodForPreset(DateRangePreset::Yesterday, $now));
        $yesterdaySales = $yesterday['sales_count'];

        return [
            $this->moneyStat('Revenue', $today['revenue'], $yesterday['revenue'], $yesterdaySales),
            $this->moneyStat('Profit', $today['profit'], $yesterday['profit'], $yesterdaySales),
            $this->countStat('Sales', $today['sales_count'], $yesterdaySales, $yesterdaySales),
            $this->countStat('Items sold', $today['items_sold'], $yesterday['items_sold'], $yesterdaySales),
        ];
    }

    private function moneyStat(string $label, string $today, string $yesterday, int $yesterdaySalesCount): Stat
    {
        $todayCents = Money::toCents($today);
        $yesterdayCents = Money::toCents($yesterday);

        return $this->compare(
            Stat::make($label, self::formatMoney($todayCents)),
            $todayCents,
            $yesterdayCents,
            $yesterdaySalesCount,
            self::formatMoney($yesterdayCents),
        );
    }

    private function countStat(string $label, int $today, int $yesterday, int $yesterdaySalesCount): Stat
    {
        return $this->compare(
            Stat::make($label, (string) Number::format($today)),
            $today,
            $yesterday,
            $yesterdaySalesCount,
            (string) Number::format($yesterday),
        );
    }

    private function compare(Stat $stat, int $today, int $yesterday, int $yesterdaySalesCount, string $formattedYesterday): Stat
    {
        if ($today === $yesterday) {
            return $stat->description('Same as yesterday')->descriptionColor('gray');
        }

        if ($yesterday === 0 && $yesterdaySalesCount === 0) {
            return $stat->description('No sales yesterday')->descriptionColor('gray');
        }

        if ($yesterday <= 0) {
            return $stat->description('Yesterday: '.$formattedYesterday)->descriptionColor('gray');
        }

        $percent = self::percentChange($today, $yesterday);
        $formatted = (string) Number::format(abs($percent));

        if ($percent === 0) {
            return $stat->description('0% vs yesterday')->descriptionColor('gray');
        }

        if ($percent > 0) {
            return $stat->description('+'.$formatted.'% vs yesterday')
                ->descriptionIcon(Heroicon::ArrowTrendingUp)
                ->descriptionColor('success');
        }

        return $stat->description('-'.$formatted.'% vs yesterday')
            ->descriptionIcon(Heroicon::ArrowTrendingDown)
            ->descriptionColor('danger');
    }

    /**
     * Percent change rounded half away from zero, integers only. Precondition: $yesterday > 0.
     * 200 * |delta| overflows only above ~4.6e16 cents a day, which is not guarded.
     */
    private static function percentChange(int $today, int $yesterday): int
    {
        $delta = abs($today - $yesterday);
        $percent = intdiv(200 * $delta + $yesterday, 2 * $yesterday);

        return $today < $yesterday ? -$percent : $percent;
    }

    private static function formatMoney(int $cents): string
    {
        return (string) Number::currency($cents / 100, ShopContext::currency(), config('app.locale'));
    }
}
