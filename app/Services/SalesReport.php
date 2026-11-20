<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Read-only sales figures for a period (the single source for the Phase 7 dashboard widgets).
 *
 * Cash-flow rule: non-voided sales count on their sold_at, refunds are deducted on their refunded_at.
 * This differs on purpose from the 6.1 sales-history summary, which deducts each listed sale's own refunds
 * whatever their date; SalesReport deducts refunds made in the period whatever the sale date. Both agree
 * when no refund crosses the period boundary.
 *
 * The period is always half-open [start, end): the start is inclusive and the end exclusive, whatever the
 * CarbonPeriod options, interval or recurrences say. An end not after the start matches nothing.
 *
 * This service performs no authorization and exposes cost and profit: call it only from Owner-gated code
 * (the Filament owner panel), never from Staff Inertia pages or shared props.
 *
 * All sums are integer cents; money is returned as 2-decimal strings.
 */
final class SalesReport
{
    /**
     * Revenue and profit are net of refunds made in the period; items_sold is net too; sales_count is gross.
     * Revenue, profit and items_sold can be negative in a refund-only period.
     *
     * @return array{revenue: string, profit: string, sales_count: int, items_sold: int}
     *
     * @throws InvalidArgumentException When the period has no end date.
     */
    public function summary(CarbonPeriod $period): array
    {
        [$start, $end] = $this->bounds($period);

        [$sold, $unitsSold, $refunded, $unitsRefunded] = DB::transaction(function () use ($start, $end): array {
            $sold = Sale::query()
                ->countable()
                ->where('sold_at', '>=', $start)
                ->where('sold_at', '<', $end)
                ->toBase()
                ->selectRaw('COUNT(*) AS sales_count, COALESCE(SUM(ROUND(total_amount * 100)), 0) AS revenue_cents, COALESCE(SUM(ROUND(total_cost * 100)), 0) AS cost_cents')
                ->first();

            $unitsSold = SaleItem::query()
                ->whereIn('sale_id', $this->countableSalesIn($start, $end))
                ->toBase()
                ->selectRaw('COALESCE(SUM(quantity), 0) AS units')
                ->first();

            $refunded = $this->refundsIn($start, $end)
                ->toBase()
                ->selectRaw('COALESCE(SUM(ROUND(amount * 100)), 0) AS amount_cents, COALESCE(SUM(ROUND(cost_amount * 100)), 0) AS cost_cents')
                ->first();

            $unitsRefunded = SaleRefundItem::query()
                ->whereIn('sale_refund_id', $this->refundsIn($start, $end)->select('id'))
                ->toBase()
                ->selectRaw('COALESCE(SUM(quantity), 0) AS units')
                ->first();

            return [$sold, $unitsSold, $refunded, $unitsRefunded];
        });

        $revenue = $this->integer($sold?->revenue_cents);
        $cost = $this->integer($sold?->cost_cents);
        $refundAmount = $this->integer($refunded?->amount_cents);
        $refundCost = $this->integer($refunded?->cost_cents);

        return [
            'revenue' => Money::fromCents($revenue - $refundAmount),
            'profit' => Money::fromCents(($revenue - $cost) - ($refundAmount - $refundCost)),
            'sales_count' => $this->integer($sold?->sales_count),
            'items_sold' => $this->integer($unitsSold?->units) - $this->integer($unitsRefunded?->units),
        ];
    }

    /**
     * Best-selling products by net quantity (sold by sold_at minus refunded by refunded_at); products with
     * net quantity of 0 or less are left out. Ties: higher revenue first, then lower product id.
     * Names are the current product names (archived products included).
     *
     * @return list<array{product_id: int, name: string, quantity: int, revenue: string, profit: string}>
     *
     * @throws InvalidArgumentException When the period has no end date or the limit is below 1.
     */
    public function topProducts(CarbonPeriod $period, int $limit): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The limit must be at least 1.');
        }

        [$start, $end] = $this->bounds($period);

        $soldLines = DB::table('sale_items')
            ->whereIn('sale_items.sale_id', $this->countableSalesIn($start, $end))
            ->selectRaw('sale_items.product_id AS product_id, sale_items.quantity AS quantity, ROUND(sale_items.line_total * 100) AS amount_cents, ROUND(sale_items.line_cost * 100) AS cost_cents');

        $refundedLines = DB::table('sale_refund_items')
            ->join('sale_items', 'sale_items.id', '=', 'sale_refund_items.sale_item_id')
            ->whereIn('sale_refund_items.sale_refund_id', $this->refundsIn($start, $end)->select('id'))
            ->selectRaw('sale_items.product_id AS product_id, -sale_refund_items.quantity AS quantity, -ROUND(sale_refund_items.amount * 100) AS amount_cents, -ROUND(sale_refund_items.cost_amount * 100) AS cost_cents');

        $rows = DB::query()
            ->fromSub($soldLines->unionAll($refundedLines), 'report_lines')
            ->join('products', 'products.id', '=', 'report_lines.product_id')
            ->selectRaw('report_lines.product_id AS product_id, products.name AS name, SUM(report_lines.quantity) AS quantity, SUM(report_lines.amount_cents) AS revenue_cents, SUM(report_lines.cost_cents) AS cost_cents')
            ->groupBy('report_lines.product_id', 'products.name')
            ->havingRaw('SUM(report_lines.quantity) > 0')
            ->orderByRaw('SUM(report_lines.quantity) DESC, SUM(report_lines.amount_cents) DESC, report_lines.product_id ASC')
            ->limit($limit)
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $revenue = $this->integer($row->revenue_cents);

            $result[] = [
                'product_id' => $this->integer($row->product_id),
                'name' => (string) $row->name,
                'quantity' => $this->integer($row->quantity),
                'revenue' => Money::fromCents($revenue),
                'profit' => Money::fromCents($revenue - $this->integer($row->cost_cents)),
            ];
        }

        return $result;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} Half-open UTC bounds [start, end).
     *
     * @throws InvalidArgumentException When the period has no end date or a bound has microseconds.
     */
    private function bounds(CarbonPeriod $period): array
    {
        $end = $period->getEndDate() ?? throw new InvalidArgumentException('A sales report period needs an end date.');

        $start = CarbonImmutable::instance($period->getStartDate())->utc();
        $end = CarbonImmutable::instance($end)->utc();

        if ($start->microsecond !== 0 || $end->microsecond !== 0) {
            throw new InvalidArgumentException('Sales report period bounds must be whole seconds.');
        }

        return [$start, $end];
    }

    /**
     * Ids of non-voided sales sold in [start, end).
     *
     * @return Builder<Sale>
     */
    private function countableSalesIn(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return Sale::query()
            ->countable()
            ->where('sold_at', '>=', $start)
            ->where('sold_at', '<', $end)
            ->select('id');
    }

    /**
     * Refunds of non-voided sales made in [start, end).
     *
     * @return Builder<SaleRefund>
     */
    private function refundsIn(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return SaleRefund::query()
            ->whereIn('sale_id', Sale::query()->countable()->select('id'))
            ->where('refunded_at', '>=', $start)
            ->where('refunded_at', '<', $end);
    }

    /**
     * Whole cents or counts from a database aggregate (SQLite returns REAL, MySQL DECIMAL strings).
     *
     * @throws UnexpectedValueException When the value is not numeric.
     */
    private function integer(mixed $value): int
    {
        return match (true) {
            $value === null => 0,
            is_int($value) => $value,
            is_numeric($value) => (int) round((float) $value),
            default => throw new UnexpectedValueException('Unexpected aggregate value of type '.get_debug_type($value).'.'),
        };
    }
}
