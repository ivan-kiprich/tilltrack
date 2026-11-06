<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Role;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use App\Settings\ShopSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\DemoCatalogue;
use Database\Seeders\Support\ReportsToConsole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Local-only demo dataset: products, stock receipts, ~30 days of sales, voids and refunds.
 *
 * Refuses to run outside the local environment and skips when demo data already exists
 * (use `migrate:fresh --seed` to reset). Demo logins exist only here: owner@example.com
 * (when no Owner exists) and staff@example.com, both with the password "password".
 *
 * The timeline is planned in memory with a fixed random seed (no Faker), initial stock is then
 * sized from the planned demand so quantities never go negative and the low/out-of-stock targets
 * are hit, and finally everything is written in time order inside one transaction.
 *
 * The stock ledger is written directly rather than through RecordSale, VoidSale and RefundSale,
 * which do not exist yet. ChangeStock exists now (phase 4.1) but the refactor onto it is still
 * deferred until those actions land (5.1, 6.3, 6.4). Invariant tests guard the result in the meantime.
 * Demo products are created without audit rows (activity logging is suspended for that loop).
 *
 * @phpstan-type ProductPlan array{category: string, name: string, sku: string|null, cost: int, price: int, threshold: int|null, role: string, initial: int}
 * @phpstan-type ItemPlan array{product: int, qty: int}
 * @phpstan-type RefundLine array{item: int, qty: int, returned: bool}
 * @phpstan-type SalePlan array{at: CarbonImmutable, user: string, items: list<ItemPlan>, void: array{at: CarbonImmutable, reason: string}|null, refund: array{at: CarbonImmutable, reason: string, lines: list<RefundLine>}|null}
 * @phpstan-type ReceiptPlan array{at: CarbonImmutable, note: string, lines: list<ItemPlan>}
 * @phpstan-type EventPlan array{at: CarbonImmutable, seq: int, kind: string, ref: int}
 * @phpstan-type StockLine array{product: int, change: int, type: StockMovementType}
 */
final class DemoSeeder extends Seeder
{
    use ReportsToConsole;

    public const string DEMO_PASSWORD = 'password';

    public const string OWNER_EMAIL = 'owner@example.com';

    public const string STAFF_EMAIL = 'staff@example.com';

    private const int SEED = 20261029;

    private const string ROLE_NORMAL = 'normal';

    private const string ROLE_LOW = 'low';

    private const string ROLE_OUT = 'out';

    /**
     * @var list<string>
     */
    private const array VOID_REASONS = [
        'Wrong item scanned',
        'Customer changed their mind at the till',
        'Duplicate sale entered by mistake',
        'Payment failed',
    ];

    /**
     * @var list<string>
     */
    private const array FORCED_FOLLOW_UPS = ['void', 'partial_return', 'full_return', 'partial_no_return'];

    /**
     * @var list<string>
     */
    private const array REFUND_REASONS = [
        'Defective product',
        'Wrong model purchased',
        'Customer changed their mind',
        'Item not as described',
    ];

    public function __construct(
        private readonly int $productCount = 200,
        private readonly int $days = 30,
    ) {}

    public function run(): void
    {
        if (! app()->isLocal()) {
            $this->error('DemoSeeder runs only in the local environment.');

            return;
        }

        if (User::query()->where('email', self::STAFF_EMAIL)->exists()
            || Product::withTrashed()->exists()
            || Sale::query()->exists()) {
            $this->info('Demo data already exists; use migrate:fresh --seed to reset.');

            return;
        }

        $this->call([RoleSeeder::class, CategorySeeder::class]);

        if (User::role(Role::Owner->value)->doesntExist() && User::query()->where('email', self::OWNER_EMAIL)->exists()) {
            $this->warn('Demo not seeded: '.self::OWNER_EMAIL.' exists but is not an owner.');

            return;
        }

        $settings = app(ShopSettings::class);
        $rng = new Randomizer(new Mt19937(self::SEED));
        $now = CarbonImmutable::now()->setTimezone($settings->timezone);

        $productCount = max(1, min($this->productCount, DemoCatalogue::size()));
        $days = max(1, $this->days);

        $products = $this->planProducts($rng, $productCount, max(1, $settings->low_stock_threshold));
        $targets = array_keys(array_filter($products, static fn (array $product): bool => $product['role'] !== self::ROLE_NORMAL));
        $firstDay = $now->startOfDay()->subDays($days - 1)->startOfDay();

        $sales = $this->planSales($rng, $products, $targets, $now, $firstDay, $days);
        $receipts = $this->planReceipts($rng, $products, $now, $firstDay, $days);
        $events = $this->planEvents($products, $sales, $receipts, $firstDay);
        $products = $this->sizeInitialStock($rng, $products, $sales, $receipts, $events);

        $summary = DB::transaction(fn (): array => $this->write($products, $sales, $receipts, $events));

        $this->info(sprintf(
            'Demo data seeded: %d products, %d sales (%d voided, %d refunds), %d stock movements.',
            count($products),
            $summary['sales'],
            $summary['voids'],
            $summary['refunds'],
            $summary['movements'],
        ));
        $this->info(sprintf('Demo logins (local only): %s / %s', self::STAFF_EMAIL, self::DEMO_PASSWORD));
    }

    /**
     * @return list<ProductPlan>
     */
    private function planProducts(Randomizer $rng, int $count, int $globalThreshold): array
    {
        $catalogue = DemoCatalogue::all();
        $categories = array_keys($catalogue);
        $roles = array_fill(0, $count, self::ROLE_NORMAL);

        if ($count >= 2) {
            $lowCount = max(1, (int) round($count * 0.06));
            $outCount = max(1, (int) round($count * 0.04));
            $order = $rng->shuffleArray(range(0, $count - 1));

            foreach (array_slice($order, 0, $lowCount) as $index) {
                $roles[$index] = self::ROLE_LOW;
            }

            foreach (array_slice($order, $lowCount, $outCount) as $index) {
                $roles[$index] = self::ROLE_OUT;
            }
        }

        $products = [];

        for ($i = 0; $i < $count; $i++) {
            $category = $categories[$i % count($categories)];
            $entry = $catalogue[$category][intdiv($i, count($categories))];
            $threshold = ($i === 1 || $this->chance($rng, 15)) ? $rng->getInt(2, 15) : null;

            $products[] = [
                'category' => $category,
                'name' => $entry['name'],
                'sku' => ($i === 0 || $this->chance($rng, 60)) ? sprintf('DEMO-%04d', $i + 1) : null,
                'cost' => $entry['cost'],
                'price' => $entry['price'],
                'threshold' => $roles[$i] === self::ROLE_LOW ? ($threshold ?? $globalThreshold) : $threshold,
                'role' => $roles[$i],
                'initial' => 0,
            ];
        }

        return $products;
    }

    /**
     * @param  list<ProductPlan>  $products
     * @param  list<int>  $targets
     * @return list<SalePlan>
     */
    private function planSales(Randomizer $rng, array $products, array $targets, CarbonImmutable $now, CarbonImmutable $firstDay, int $days): array
    {
        $times = [];

        for ($day = 0; $day < $days; $day++) {
            $start = $firstDay->addDays($day)->startOfDay();
            $begin = $start->setTime(9, 0);
            $end = $start->setTime(20, 0);

            if ($end->greaterThan($now)) {
                $end = $now;
            }

            if ($end->getTimestamp() - $begin->getTimestamp() < 1800) {
                $begin = $start;
            }

            if ($end->getTimestamp() <= $begin->getTimestamp()) {
                continue;
            }

            for ($n = $rng->getInt(3, 10); $n > 0; $n--) {
                $times[] = $rng->getInt($begin->getTimestamp(), $end->getTimestamp());
            }
        }

        sort($times);

        $total = count($times);
        $forced = [];

        foreach ($targets as $position => $product) {
            $forced[intdiv($position * $total, max(1, count($targets)))][] = $product;
        }

        $targetSet = array_flip($targets);
        $productTotal = count($products);
        $sales = [];

        foreach ($times as $position => $timestamp) {
            $picked = [];
            $wanted = min($productTotal, $this->weightedItemCount($rng));

            while (count($picked) < $wanted) {
                $picked[$rng->getInt(0, $productTotal - 1)] = true;
            }

            foreach ($forced[$position] ?? [] as $product) {
                $picked[$product] = true;
            }

            $items = [];

            foreach (array_keys($picked) as $product) {
                $items[] = ['product' => $product, 'qty' => $rng->getInt(1, 3)];
            }

            $sales[] = [
                'at' => CarbonImmutable::createFromTimestamp($timestamp, $now->getTimezone()),
                'user' => $this->chance($rng, 60) ? 'staff' : 'owner',
                'items' => $items,
                'void' => null,
                'refund' => null,
            ];
        }

        return $this->planFollowUps($rng, $sales, $targetSet, $now);
    }

    /**
     * @param  list<SalePlan>  $sales
     * @param  array<int, int>  $targetSet
     * @return list<SalePlan>
     */
    private function planFollowUps(Randomizer $rng, array $sales, array $targetSet, CarbonImmutable $now): array
    {
        $forcedIndex = 0;

        foreach ($sales as $key => $sale) {
            foreach ($sale['items'] as $item) {
                if (isset($targetSet[$item['product']])) {
                    continue 2;
                }
            }

            $elapsed = $now->getTimestamp() - $sale['at']->getTimestamp();
            $totalQuantity = array_sum(array_column($sale['items'], 'qty'));
            $canVoid = $elapsed >= 300;
            $canRefund = $elapsed >= 3600;
            $role = null;

            $next = self::FORCED_FOLLOW_UPS[$forcedIndex] ?? null;

            if ($next === 'void' && $canVoid) {
                $role = $next;
                $forcedIndex++;
            } elseif ($next === 'full_return' && $canRefund) {
                $role = $next;
                $forcedIndex++;
            } elseif (($next === 'partial_return' || $next === 'partial_no_return') && $canRefund && $totalQuantity >= 2) {
                $role = $next;
                $forcedIndex++;
            } elseif ($next === null) {
                $roll = $rng->getInt(1, 100);

                if ($roll <= 4 && $canVoid) {
                    $role = 'void';
                } elseif ($roll > 4 && $roll <= 12 && $canRefund) {
                    $role = ($totalQuantity >= 2 && $this->chance($rng, 50)) ? 'partial_random' : 'full_random';
                }
            }

            if ($role === 'void') {
                $sales[$key]['void'] = [
                    'at' => $sale['at']->addSeconds($rng->getInt(300, min(7200, $elapsed))),
                    'reason' => self::VOID_REASONS[$rng->getInt(0, count(self::VOID_REASONS) - 1)],
                ];
            } elseif ($role !== null) {
                $partial = str_starts_with($role, 'partial');
                $returned = match ($role) {
                    'partial_no_return' => false,
                    'partial_return', 'full_return' => true,
                    default => null,
                };

                $sales[$key]['refund'] = [
                    'at' => $sale['at']->addSeconds($rng->getInt(3600, min(72 * 3600, $elapsed))),
                    'reason' => self::REFUND_REASONS[$rng->getInt(0, count(self::REFUND_REASONS) - 1)],
                    'lines' => $this->planRefundLines($rng, $sale['items'], $partial, $returned),
                ];
            }
        }

        return $sales;
    }

    /**
     * @param  list<ItemPlan>  $items
     * @return list<RefundLine>
     */
    private function planRefundLines(Randomizer $rng, array $items, bool $partial, ?bool $returned): array
    {
        $lines = [];

        if ($partial && count($items) >= 2) {
            $index = $rng->getInt(0, count($items) - 1);
            $lines[] = ['item' => $index, 'qty' => $items[$index]['qty'], 'returned' => $returned ?? $this->chance($rng, 70)];

            return $lines;
        }

        if ($partial) {
            $lines[] = ['item' => 0, 'qty' => $rng->getInt(1, $items[0]['qty'] - 1), 'returned' => $returned ?? $this->chance($rng, 70)];

            return $lines;
        }

        foreach ($items as $index => $item) {
            $lines[] = ['item' => $index, 'qty' => $item['qty'], 'returned' => $returned ?? $this->chance($rng, 70)];
        }

        return $lines;
    }

    /**
     * @param  list<ProductPlan>  $products
     * @return list<ReceiptPlan>
     */
    private function planReceipts(Randomizer $rng, array $products, CarbonImmutable $now, CarbonImmutable $firstDay, int $days): array
    {
        $restockable = array_keys(array_filter($products, static fn (array $product): bool => $product['role'] === self::ROLE_NORMAL));
        $receipts = [];

        if ($days < 2 || $restockable === []) {
            return $receipts;
        }

        for ($weekStart = 0; $weekStart <= $days - 2; $weekStart += 7) {
            $lastDay = min($weekStart + 6, $days - 2);

            for ($n = $rng->getInt(1, 3); $n > 0; $n--) {
                $lines = [];

                foreach ($rng->pickArrayKeys($restockable, min(count($restockable), $rng->getInt(4, 8))) as $key) {
                    $lines[] = ['product' => $restockable[$key], 'qty' => $rng->getInt(10, 40)];
                }

                $receipts[] = [
                    'at' => $firstDay->addDays($rng->getInt($weekStart, $lastDay))->startOfDay()->setTime(8, $rng->getInt(0, 50), $rng->getInt(0, 59)),
                    'note' => 'Weekly restock',
                    'lines' => $lines,
                ];
            }
        }

        return $receipts;
    }

    /**
     * @param  list<ProductPlan>  $products
     * @param  list<SalePlan>  $sales
     * @param  list<ReceiptPlan>  $receipts
     * @return list<EventPlan>
     */
    private function planEvents(array $products, array $sales, array $receipts, CarbonImmutable $firstDay): array
    {
        $events = [];
        $sequence = 0;

        foreach (array_keys($products) as $product) {
            $events[] = ['at' => $firstDay->subHour()->addSeconds($product), 'seq' => $sequence++, 'kind' => 'initial', 'ref' => $product];
        }

        foreach ($receipts as $key => $receipt) {
            $events[] = ['at' => $receipt['at'], 'seq' => $sequence++, 'kind' => 'receipt', 'ref' => $key];
        }

        foreach ($sales as $key => $sale) {
            $events[] = ['at' => $sale['at'], 'seq' => $sequence++, 'kind' => 'sale', 'ref' => $key];

            if ($sale['void'] !== null) {
                $events[] = ['at' => $sale['void']['at'], 'seq' => $sequence++, 'kind' => 'void', 'ref' => $key];
            }

            if ($sale['refund'] !== null) {
                $events[] = ['at' => $sale['refund']['at'], 'seq' => $sequence++, 'kind' => 'refund', 'ref' => $key];
            }
        }

        usort($events, static fn (array $a, array $b): int => [$a['at']->getTimestamp(), $a['seq']] <=> [$b['at']->getTimestamp(), $b['seq']]);

        return $events;
    }

    /**
     * Size each product's initial stock from the planned demand so that quantity never goes
     * negative and low/out-of-stock targets end exactly where planned.
     *
     * @param  list<ProductPlan>  $products
     * @param  list<SalePlan>  $sales
     * @param  list<ReceiptPlan>  $receipts
     * @param  list<EventPlan>  $events
     * @return list<ProductPlan>
     */
    private function sizeInitialStock(Randomizer $rng, array $products, array $sales, array $receipts, array $events): array
    {
        $balance = array_fill(0, count($products), 0);
        $lowest = $balance;

        foreach ($events as $event) {
            foreach ($this->stockLines($event, $sales, $receipts) as $line) {
                $balance[$line['product']] += $line['change'];
                $lowest[$line['product']] = min($lowest[$line['product']], $balance[$line['product']]);
            }
        }

        foreach ($products as $index => $product) {
            $required = -$lowest[$index];
            $spare = match (true) {
                $product['role'] === self::ROLE_OUT && $required > 0 => 0,
                $product['role'] === self::ROLE_LOW && $required > 0 => $rng->getInt(1, max(1, $product['threshold'] ?? 1)),
                default => $rng->getInt(20, 60),
            };

            if ($required === 0 && $product['role'] !== self::ROLE_NORMAL) {
                $products[$index]['role'] = self::ROLE_NORMAL;
                $spare = $rng->getInt(20, 60);
            }

            $products[$index]['initial'] = $required + $spare;
        }

        return $products;
    }

    /**
     * @param  list<ProductPlan>  $products
     * @param  list<SalePlan>  $sales
     * @param  list<ReceiptPlan>  $receipts
     * @param  list<EventPlan>  $events
     * @return array{sales: int, voids: int, refunds: int, movements: int}
     */
    private function write(array $products, array $sales, array $receipts, array $events): array
    {
        $owner = $this->resolveOwner();
        $staff = $this->createUser('Demo Staff', self::STAFF_EMAIL, Role::Staff);
        $users = ['owner' => $owner->id, 'staff' => $staff->id];
        $categoryIds = Category::query()->pluck('id', 'name');

        $productIds = [];
        $quantities = [];

        activity()->withoutLogging(function () use ($products, $categoryIds, $events, &$productIds, &$quantities): void {
            foreach ($products as $index => $plan) {
                $product = new Product([
                    'category_id' => $categoryIds[$plan['category']],
                    'name' => $plan['name'],
                    'sku' => $plan['sku'],
                    'purchase_price' => Money::fromCents($plan['cost']),
                    'selling_price' => Money::fromCents($plan['price']),
                    'low_stock_threshold' => $plan['threshold'],
                ]);
                $product->forceFill($this->timestamps($events[0]['at']));
                $product->save();

                $productIds[$index] = $product->id;
                $quantities[$index] = 0;
            }
        });

        $saleModels = [];
        $itemIds = [];
        $summary = ['sales' => 0, 'voids' => 0, 'refunds' => 0, 'movements' => 0];

        foreach ($events as $event) {
            $at = $event['at'];
            $reference = null;

            if ($event['kind'] === 'initial') {
                $reference = null;
            } elseif ($event['kind'] === 'receipt') {
                $plan = $receipts[$event['ref']];
                $reference = new StockReceipt([
                    'user_id' => $owner->id,
                    'note' => $plan['note'],
                    'received_at' => $this->applicationTime($at),
                ]);
                $reference->forceFill($this->timestamps($at))->save();
            } elseif ($event['kind'] === 'sale') {
                ['sale' => $reference, 'items' => $itemIds[$event['ref']]] = $this->writeSale($sales[$event['ref']], $products, $productIds, $users, $at);
                $saleModels[$event['ref']] = $reference;
                $summary['sales']++;
            } elseif ($event['kind'] === 'void') {
                $reference = $saleModels[$event['ref']];
                $plan = $sales[$event['ref']];
                Sale::query()->whereKey($reference->id)->update([
                    'status' => SaleStatus::Voided->value,
                    'voided_at' => $this->databaseTime($at),
                    'voided_by' => $owner->id,
                    'void_reason' => $plan['void']['reason'] ?? null,
                    'updated_at' => $this->databaseTime($at),
                ]);
                $summary['voids']++;
            } else {
                $reference = $this->writeRefund($sales[$event['ref']], $saleModels[$event['ref']], $itemIds[$event['ref']], $products, $owner->id, $at);
                $summary['refunds']++;
            }

            if ($event['kind'] === 'initial') {
                $lines = [['product' => $event['ref'], 'change' => $products[$event['ref']]['initial'], 'type' => StockMovementType::Initial]];
            } else {
                $lines = $this->stockLines($event, $sales, $receipts);
            }

            $actor = match ($event['kind']) {
                'sale' => $users[$sales[$event['ref']]['user']],
                default => $owner->id,
            };

            foreach ($lines as $line) {
                $quantities[$line['product']] += $line['change'];

                $movement = new StockMovement([
                    'product_id' => $productIds[$line['product']],
                    'user_id' => $actor,
                    'type' => $line['type'],
                    'quantity_change' => $line['change'],
                    'quantity_after' => $quantities[$line['product']],
                    'reference_type' => $reference?->getMorphClass(),
                    'reference_id' => $reference?->getKey(),
                ]);
                $movement->forceFill($this->timestamps($at))->save();
                $summary['movements']++;
            }
        }

        foreach ($quantities as $index => $quantity) {
            Product::query()->whereKey($productIds[$index])->update(['quantity' => $quantity]);
        }

        return $summary;
    }

    /**
     * @param  SalePlan  $plan
     * @param  list<ProductPlan>  $products
     * @param  array<int, int>  $productIds
     * @param  array<string, int>  $users
     * @return array{sale: Sale, items: list<int>}
     */
    private function writeSale(array $plan, array $products, array $productIds, array $users, CarbonImmutable $at): array
    {
        $totalCents = 0;
        $costCents = 0;

        foreach ($plan['items'] as $item) {
            $totalCents += $products[$item['product']]['price'] * $item['qty'];
            $costCents += $products[$item['product']]['cost'] * $item['qty'];
        }

        $sale = new Sale;
        $sale->forceFill([
            'user_id' => $users[$plan['user']],
            'status' => SaleStatus::Completed,
            'total_amount' => Money::fromCents($totalCents),
            'total_cost' => Money::fromCents($costCents),
            'sold_at' => $this->applicationTime($at),
            'idempotency_key' => (string) Str::uuid(),
            ...$this->timestamps($at),
        ]);
        $sale->save();

        Sale::query()->whereKey($sale->id)->update([
            'number' => 'S-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT),
            'updated_at' => $this->databaseTime($at),
        ]);

        $itemIds = [];

        foreach ($plan['items'] as $item) {
            $product = $products[$item['product']];
            $saleItem = new SaleItem;
            $saleItem->forceFill([
                'sale_id' => $sale->id,
                'product_id' => $productIds[$item['product']],
                'product_name' => $product['name'],
                'quantity' => $item['qty'],
                'unit_price' => Money::fromCents($product['price']),
                'unit_cost' => Money::fromCents($product['cost']),
                'line_total' => Money::fromCents($product['price'] * $item['qty']),
                'line_cost' => Money::fromCents($product['cost'] * $item['qty']),
                'refunded_quantity' => 0,
                ...$this->timestamps($at),
            ]);
            $saleItem->save();
            $itemIds[] = $saleItem->id;
        }

        return ['sale' => $sale, 'items' => $itemIds];
    }

    /**
     * @param  SalePlan  $plan
     * @param  list<int>  $itemIds
     * @param  list<ProductPlan>  $products
     */
    private function writeRefund(array $plan, Sale $sale, array $itemIds, array $products, int $ownerId, CarbonImmutable $at): SaleRefund
    {
        $refundPlan = $plan['refund'];
        $lines = $refundPlan['lines'] ?? [];
        $amountCents = 0;
        $costCents = 0;

        foreach ($lines as $line) {
            $product = $products[$plan['items'][$line['item']]['product']];
            $amountCents += $product['price'] * $line['qty'];
            $costCents += $product['cost'] * $line['qty'];
        }

        $refund = new SaleRefund;
        $refund->forceFill([
            'sale_id' => $sale->id,
            'user_id' => $ownerId,
            'reason' => $refundPlan['reason'] ?? '',
            'amount' => Money::fromCents($amountCents),
            'cost_amount' => Money::fromCents($costCents),
            'refunded_at' => $this->applicationTime($at),
            ...$this->timestamps($at),
        ])->save();

        foreach ($lines as $line) {
            $product = $products[$plan['items'][$line['item']]['product']];
            $refundItem = new SaleRefundItem;
            $refundItem->forceFill([
                'sale_refund_id' => $refund->id,
                'sale_item_id' => $itemIds[$line['item']],
                'quantity' => $line['qty'],
                'amount' => Money::fromCents($product['price'] * $line['qty']),
                'cost_amount' => Money::fromCents($product['cost'] * $line['qty']),
                'returned_to_stock' => $line['returned'],
                ...$this->timestamps($at),
            ])->save();

            SaleItem::query()->whereKey($itemIds[$line['item']])->update([
                'refunded_quantity' => $line['qty'],
                'updated_at' => $this->databaseTime($at),
            ]);
        }

        $refundedByItem = array_column($lines, 'qty', 'item');
        $fullyRefunded = true;

        foreach ($plan['items'] as $index => $item) {
            if (($refundedByItem[$index] ?? 0) < $item['qty']) {
                $fullyRefunded = false;
            }
        }

        Sale::query()->whereKey($sale->id)->update([
            'status' => ($fullyRefunded ? SaleStatus::Refunded : SaleStatus::PartiallyRefunded)->value,
            'updated_at' => $this->databaseTime($at),
        ]);

        return $refund;
    }

    /**
     * The stock changes caused by one planned event (initial stock is handled by the caller).
     *
     * @param  EventPlan  $event
     * @param  list<SalePlan>  $sales
     * @param  list<ReceiptPlan>  $receipts
     * @return list<StockLine>
     */
    private function stockLines(array $event, array $sales, array $receipts): array
    {
        $lines = [];

        switch ($event['kind']) {
            case 'receipt':
                foreach ($receipts[$event['ref']]['lines'] as $item) {
                    $lines[] = ['product' => $item['product'], 'change' => $item['qty'], 'type' => StockMovementType::StockIn];
                }
                break;
            case 'sale':
                foreach ($sales[$event['ref']]['items'] as $item) {
                    $lines[] = ['product' => $item['product'], 'change' => -$item['qty'], 'type' => StockMovementType::Sale];
                }
                break;
            case 'void':
                foreach ($sales[$event['ref']]['items'] as $item) {
                    $lines[] = ['product' => $item['product'], 'change' => $item['qty'], 'type' => StockMovementType::Void];
                }
                break;
            case 'refund':
                $sale = $sales[$event['ref']];

                foreach ($sale['refund']['lines'] ?? [] as $line) {
                    if ($line['returned']) {
                        $lines[] = ['product' => $sale['items'][$line['item']]['product'], 'change' => $line['qty'], 'type' => StockMovementType::Refund];
                    }
                }
                break;
        }

        return $lines;
    }

    private function resolveOwner(): User
    {
        $owner = User::role(Role::Owner->value)->orderBy('id')->first();

        return $owner ?? $this->createUser('Demo Owner', self::OWNER_EMAIL, Role::Owner);
    }

    private function createUser(string $name, string $email, Role $role): User
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => self::DEMO_PASSWORD,
            'is_active' => true,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->syncRoles([$role->value]);

        return $user;
    }

    private function chance(Randomizer $rng, int $percent): bool
    {
        return $rng->getInt(1, 100) <= $percent;
    }

    private function weightedItemCount(Randomizer $rng): int
    {
        $roll = $rng->getInt(1, 100);

        return match (true) {
            $roll <= 35 => 1,
            $roll <= 70 => 2,
            $roll <= 90 => 3,
            default => 4,
        };
    }

    private function applicationTime(CarbonImmutable $time): CarbonImmutable
    {
        return $time->setTimezone(date_default_timezone_get());
    }

    private function databaseTime(CarbonImmutable $time): string
    {
        return $this->applicationTime($time)->format('Y-m-d H:i:s');
    }

    /**
     * @return array{created_at: CarbonImmutable, updated_at: CarbonImmutable}
     */
    private function timestamps(CarbonImmutable $time): array
    {
        $applicationTime = $this->applicationTime($time);

        return ['created_at' => $applicationTime, 'updated_at' => $applicationTime];
    }
}
