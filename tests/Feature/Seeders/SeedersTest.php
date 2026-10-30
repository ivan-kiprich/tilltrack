<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\OwnerSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\Support\DemoCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

afterEach(function (): void {
    app()->detectEnvironment(fn (): string => 'testing');
});

/**
 * @param  class-string<Seeder>  $class
 */
function seedersRun(string $class): void
{
    app()->make($class)->setContainer(app())->__invoke();
}

function seedersSetOwnerConfig(?string $name = 'Boss', ?string $email = 'boss@example.test', ?string $password = 'secret-pass-123'): void
{
    config(['app.owner' => ['name' => $name, 'email' => $email, 'password' => $password]]);
}

function seedersForceEnvironment(string $environment): void
{
    app()->detectEnvironment(fn (): string => $environment);
}

function seedersRunDemo(int $products = 24, int $days = 5): void
{
    seedersForceEnvironment('local');
    (new DemoSeeder($products, $days))->setContainer(app())->__invoke();
}

/**
 * @return array<string, int>
 */
function seedersDemoCounts(): array
{
    return [
        'users' => DB::table('users')->count(),
        'products' => DB::table('products')->count(),
        'sales' => DB::table('sales')->count(),
        'movements' => DB::table('stock_movements')->count(),
        'receipts' => DB::table('stock_receipts')->count(),
        'refunds' => DB::table('sale_refunds')->count(),
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function seedersRows(string $table, string $orderBy = 'id'): array
{
    return DB::table($table)->orderBy($orderBy)->get()->map(fn (object $row): array => (array) $row)->all();
}

function seedersCents(mixed $amount): int
{
    return Money::toCents((string) $amount);
}

function seedersDemoOutput(): string
{
    seedersForceEnvironment('local');
    Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

    return Artisan::output();
}

test('database seeder twice creates roles, categories and the owner once without a test user', function (): void {
    seedersSetOwnerConfig();

    seedersRun(DatabaseSeeder::class);
    seedersRun(DatabaseSeeder::class);

    expect(SpatieRole::query()->pluck('guard_name', 'name')->all())->toBe(['owner' => 'web', 'staff' => 'web'])
        ->and(Category::query()->count())->toBe(7)
        ->and(Category::query()->pluck('name')->sort()->values()->all())->toBe(collect(CategorySeeder::NAMES)->sort()->values()->all())
        ->and(User::query()->count())->toBe(1)
        ->and(User::role(Role::Owner->value)->count())->toBe(1)
        ->and(User::query()->where('email', 'test@example.com')->exists())->toBeFalse()
        ->and(Product::query()->count())->toBe(0);
});

test('database seeder does not seed demo data outside the local environment', function (): void {
    seedersSetOwnerConfig();

    seedersRun(DatabaseSeeder::class);

    expect(Product::query()->count())->toBe(0)
        ->and(DB::table('sales')->count())->toBe(0)
        ->and(User::query()->where('email', DemoSeeder::STAFF_EMAIL)->exists())->toBeFalse();
});

test('database seeder seeds demo data in the local environment', function (): void {
    seedersSetOwnerConfig();
    seedersForceEnvironment('local');

    seedersRun(DatabaseSeeder::class);

    expect(Product::query()->count())->toBe(200)
        ->and(User::query()->where('email', DemoSeeder::STAFF_EMAIL)->exists())->toBeTrue()
        ->and(User::query()->where('email', DemoSeeder::OWNER_EMAIL)->exists())->toBeFalse();
});

test('role seeder creates only the two roles, no permissions, and keeps other roles', function (): void {
    SpatieRole::findOrCreate('custom', 'web');

    seedersRun(RoleSeeder::class);
    seedersRun(RoleSeeder::class);

    expect(SpatieRole::query()->orderBy('name')->pluck('name')->all())->toBe(['custom', 'owner', 'staff'])
        ->and(Permission::query()->count())->toBe(0);
});

test('role seeder flushes the permission cache', function (): void {
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();
    $key = $registrar->cacheKey;
    expect($registrar->getCacheRepository()->has($key))->toBeTrue();

    seedersRun(RoleSeeder::class);

    expect($registrar->getCacheRepository()->has($key))->toBeFalse();
});

test('role seeder flushes the permission cache with model events disabled', function (): void {
    $registrar = app(PermissionRegistrar::class);
    $registrar->getPermissions();

    Model::withoutEvents(function (): void {
        seedersRun(RoleSeeder::class);
    });

    expect($registrar->getCacheRepository()->has($registrar->cacheKey))->toBeFalse()
        ->and(SpatieRole::query()->count())->toBe(2);
});

test('owner seeder creates a verified active owner with a normalised email and never prints the password', function (): void {
    seedersSetOwnerConfig('  Boss  ', '  Boss@Example.COM ', 'secret-pass-123');

    $status = Artisan::call('db:seed', ['--class' => OwnerSeeder::class]);
    $output = Artisan::output();

    $owner = User::query()->firstOrFail();

    expect($status)->toBe(0)
        ->and($owner->email)->toBe('boss@example.com')
        ->and($owner->name)->toBe('Boss')
        ->and($owner->is_active)->toBeTrue()
        ->and($owner->email_verified_at)->not->toBeNull()
        ->and(Hash::check('secret-pass-123', $owner->password))->toBeTrue()
        ->and($owner->getRoleNames()->all())->toBe(['owner'])
        ->and($output)->not->toContain('secret-pass-123');
});

test('owner seeder leaves an existing owner untouched', function (): void {
    seedersSetOwnerConfig();
    seedersRun(OwnerSeeder::class);
    $before = User::query()->firstOrFail();

    seedersSetOwnerConfig('Other Name', 'BOSS@example.test', 'another-pass-456');
    Artisan::call('db:seed', ['--class' => OwnerSeeder::class]);

    $after = User::query()->firstOrFail();

    expect(User::query()->count())->toBe(1)
        ->and($after->name)->toBe($before->name)
        ->and($after->password)->toBe($before->password)
        ->and(Artisan::output())->toContain('already exists');
});

test('owner seeder leaves an existing non-owner user untouched and warns', function (): void {
    $user = User::factory()->create(['email' => 'boss@example.test', 'name' => 'Plain User']);
    seedersSetOwnerConfig();

    Artisan::call('db:seed', ['--class' => OwnerSeeder::class]);

    expect(Artisan::output())->toContain('is not an owner')
        ->and($user->fresh()->name)->toBe('Plain User')
        ->and($user->fresh()->getRoleNames()->all())->toBe([])
        ->and(User::query()->count())->toBe(1);
});

test('owner seeder skips with a warning when configuration is missing or blank', function (?string $name, ?string $email, ?string $password): void {
    seedersSetOwnerConfig($name, $email, $password);

    Artisan::call('db:seed', ['--class' => OwnerSeeder::class]);

    expect(User::query()->count())->toBe(0)
        ->and(Artisan::output())->toContain('Owner not created');
})->with([
    'name null' => [null, 'boss@example.test', 'secret-pass-123'],
    'name blank' => ['   ', 'boss@example.test', 'secret-pass-123'],
    'email null' => ['Boss', null, 'secret-pass-123'],
    'email blank' => ['Boss', '', 'secret-pass-123'],
    'password null' => ['Boss', 'boss@example.test', null],
    'password blank' => ['Boss', 'boss@example.test', ''],
]);

test('owner seeder skips an invalid email address', function (): void {
    seedersSetOwnerConfig('Boss', 'not-an-email', 'secret-pass-123');

    Artisan::call('db:seed', ['--class' => OwnerSeeder::class]);

    expect(User::query()->count())->toBe(0)
        ->and(Artisan::output())->toContain('not a valid email');
});

test('owner seeder runs without a console command', function (): void {
    seedersSetOwnerConfig();
    seedersRun(OwnerSeeder::class);

    seedersSetOwnerConfig(null, null, null);
    seedersRun(OwnerSeeder::class);

    expect(User::query()->count())->toBe(1);
});

test('owner seeder rejects a weak password in production', function (): void {
    Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers()->symbols());
    seedersForceEnvironment('production');
    seedersSetOwnerConfig('Boss', 'boss@example.test', 'short');

    $status = Artisan::call('db:seed', ['--class' => OwnerSeeder::class, '--force' => true]);
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and(User::query()->count())->toBe(0)
        ->and($output)->toContain('too weak')
        ->and($output)->not->toContain('short"');
});

test('owner seeder reports missing configuration as an error in production', function (): void {
    seedersForceEnvironment('production');
    seedersSetOwnerConfig(null, null, null);

    Artisan::call('db:seed', ['--class' => OwnerSeeder::class, '--force' => true]);

    expect(User::query()->count())->toBe(0)
        ->and(Artisan::output())->toContain('Owner not created');
});

test('owner seeder accepts a strong password in production', function (): void {
    Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers()->symbols());
    seedersForceEnvironment('production');
    seedersSetOwnerConfig('Boss', 'boss@example.test', 'Str0ng!Passw0rd#');

    Artisan::call('db:seed', ['--class' => OwnerSeeder::class, '--force' => true]);

    $owner = User::query()->firstOrFail();

    expect($owner->hasRole('owner'))->toBeTrue()
        ->and(Hash::check('Str0ng!Passw0rd#', $owner->password))->toBeTrue()
        ->and(Artisan::output())->not->toContain('Str0ng!Passw0rd#');
});

test('category seeder creates seven roots once and keeps extra categories', function (): void {
    Category::factory()->create(['name' => 'Custom']);

    seedersRun(CategorySeeder::class);
    seedersRun(CategorySeeder::class);

    expect(Category::query()->count())->toBe(8)
        ->and(Category::query()->whereIn('name', CategorySeeder::NAMES)->count())->toBe(7)
        ->and(Category::query()->whereNotNull('parent_id')->count())->toBe(0);
});

test('category seeder restores a missing default category', function (): void {
    seedersRun(CategorySeeder::class);
    Category::query()->where('name', 'Cables')->firstOrFail()->delete();

    seedersRun(CategorySeeder::class);

    expect(Category::query()->where('name', 'Cables')->exists())->toBeTrue();
});

test('demo seeder refuses to run outside the local environment', function (string $environment): void {
    seedersForceEnvironment($environment);

    seedersRun(DemoSeeder::class);
    Artisan::call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

    expect(seedersDemoCounts())->toBe(['users' => 0, 'products' => 0, 'sales' => 0, 'movements' => 0, 'receipts' => 0, 'refunds' => 0])
        ->and(Artisan::output())->toContain('only in the local environment');
})->with(['testing', 'production']);

test('demo seeder creates users, catalogue, targets and a realistic timeline when local', function (): void {
    seedersRunDemo();

    $staff = User::query()->where('email', DemoSeeder::STAFF_EMAIL)->firstOrFail();
    $owner = User::query()->where('email', DemoSeeder::OWNER_EMAIL)->firstOrFail();
    $now = CarbonImmutable::now()->addSecond();

    $products = seedersRows('products');
    $sales = seedersRows('sales');
    $low = array_filter($products, fn (array $p): bool => $p['quantity'] >= 1 && $p['quantity'] <= ($p['low_stock_threshold'] ?? 5));
    $days = collect($sales)->map(fn (array $s): string => CarbonImmutable::parse($s['sold_at'])->toDateString())->unique();
    $refundItems = seedersRows('sale_refund_items');

    expect($staff->hasRole('staff'))->toBeTrue()
        ->and($owner->hasRole('owner'))->toBeTrue()
        ->and(Hash::check('password', $staff->password))->toBeTrue()
        ->and($products)->toHaveCount(24)
        ->and(collect($products)->whereNotNull('sku')->count())->toBeGreaterThanOrEqual(1)
        ->and(collect($products)->whereNotNull('low_stock_threshold')->count())->toBeGreaterThanOrEqual(1)
        ->and(collect($products)->where('quantity', 0)->count())->toBeGreaterThanOrEqual(1)
        ->and(count($low))->toBeGreaterThanOrEqual(1)
        ->and($days->count())->toBeGreaterThanOrEqual(2)
        ->and($days->contains(CarbonImmutable::now()->toDateString()))->toBeTrue()
        ->and(collect($sales)->where('status', 'voided')->count())->toBeGreaterThanOrEqual(1)
        ->and(collect($sales)->where('status', 'refunded')->count())->toBeGreaterThanOrEqual(1)
        ->and(collect($sales)->where('status', 'partially_refunded')->count())->toBeGreaterThanOrEqual(1)
        ->and(collect($refundItems)->where('returned_to_stock', 0)->count())->toBeGreaterThanOrEqual(1);

    foreach ($sales as $sale) {
        expect(CarbonImmutable::parse($sale['sold_at'])->lessThan($now))->toBeTrue();

        foreach (['voided_at'] as $column) {
            if ($sale[$column] !== null) {
                expect(CarbonImmutable::parse($sale[$column])->lessThan($now))->toBeTrue();
            }
        }
    }

    foreach (seedersRows('sale_refunds') as $refund) {
        expect(CarbonImmutable::parse($refund['refunded_at'])->lessThan($now))->toBeTrue();
    }

    foreach (seedersRows('stock_movements') as $movement) {
        expect(CarbonImmutable::parse($movement['created_at'])->lessThan($now))->toBeTrue();
    }
});

test('demo seeder uses an existing owner instead of creating the demo owner', function (): void {
    seedersSetOwnerConfig();
    seedersRun(RoleSeeder::class);
    seedersRun(OwnerSeeder::class);

    seedersRunDemo(12, 3);

    $ownerId = User::query()->where('email', 'boss@example.test')->firstOrFail()->id;

    expect(User::query()->where('email', DemoSeeder::OWNER_EMAIL)->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(2)
        ->and(DB::table('stock_receipts')->where('user_id', '!=', $ownerId)->count())->toBe(0);
});

test('demo seeder keeps the stock ledger consistent', function (): void {
    seedersRunDemo();

    $expectedReference = ['stock_in' => 'stock_receipt', 'sale' => 'sale', 'void' => 'sale', 'refund' => 'sale_refund'];
    $movements = collect(seedersRows('stock_movements'))->sort(fn (array $a, array $b): int => [$a['created_at'], $a['id']] <=> [$b['created_at'], $b['id']]);
    $balances = [];

    foreach ($movements as $movement) {
        $productId = $movement['product_id'];

        if (! isset($balances[$productId])) {
            expect($movement['type'])->toBe('initial');
            $balances[$productId] = 0;
        }

        $balances[$productId] += $movement['quantity_change'];

        expect($movement['quantity_after'])->toBe($balances[$productId])
            ->and($movement['quantity_after'])->toBeGreaterThanOrEqual(0);

        if ($movement['type'] === 'initial') {
            expect($movement['reference_type'])->toBeNull()
                ->and($movement['reference_id'])->toBeNull();
        } else {
            expect($movement['reference_type'])->toBe($expectedReference[$movement['type']])
                ->and($movement['reference_id'])->not->toBeNull();
        }
    }

    foreach (seedersRows('products') as $product) {
        expect($product['quantity'])->toBe($balances[$product['id']]);
    }

    $movementModels = StockMovement::query()->whereNotNull('reference_type')->get();

    foreach ($movementModels as $movementModel) {
        expect($movementModel->reference)->not->toBeNull();
    }
});

test('demo seeder keeps sales, voids and refunds consistent', function (): void {
    seedersRunDemo();

    $owners = User::role(Role::Owner->value)->pluck('id')->all();
    $items = collect(seedersRows('sale_items'))->groupBy('sale_id');
    $movements = collect(seedersRows('stock_movements'));
    $refunds = collect(seedersRows('sale_refunds'));
    $refundItems = collect(seedersRows('sale_refund_items'));
    $numbers = [];

    foreach (seedersRows('sales') as $sale) {
        $saleItems = $items[$sale['id']];
        $numbers[] = $sale['number'];

        expect($sale['number'])->toBe(sprintf('S-%06d', $sale['id']))
            ->and(seedersCents($sale['total_amount']))->toBe($saleItems->sum(fn (array $i): int => seedersCents($i['line_total'])))
            ->and(seedersCents($sale['total_cost']))->toBe($saleItems->sum(fn (array $i): int => seedersCents($i['line_cost'])));

        $saleMovements = $movements->where('reference_type', 'sale')->where('reference_id', $sale['id']);
        $sold = $saleMovements->where('type', 'sale')->sum('quantity_change');
        $voided = $saleMovements->where('type', 'void')->sum('quantity_change');

        if ($sale['status'] === 'voided') {
            expect($voided)->toBe(-$sold)
                ->and($owners)->toContain($sale['voided_by'])
                ->and($sale['void_reason'])->not->toBeNull()
                ->and(CarbonImmutable::parse($sale['voided_at'])->greaterThanOrEqualTo(CarbonImmutable::parse($sale['sold_at'])))->toBeTrue()
                ->and($refunds->where('sale_id', $sale['id'])->count())->toBe(0);
        } else {
            expect($voided)->toBe(0)
                ->and($sale['voided_at'])->toBeNull();
        }

        $saleRefunds = $refunds->where('sale_id', $sale['id']);
        $fully = true;

        foreach ($saleItems as $item) {
            $refundedQty = $refundItems->where('sale_item_id', $item['id'])->sum('quantity');
            $fully = $fully && $item['refunded_quantity'] === $item['quantity'];

            expect($item['refunded_quantity'])->toBeLessThanOrEqual($item['quantity'])
                ->and($item['refunded_quantity'])->toBe($refundedQty)
                ->and(seedersCents($item['line_total']))->toBe(seedersCents($item['unit_price']) * $item['quantity'])
                ->and(seedersCents($item['unit_price']))->toBeGreaterThan(seedersCents($item['unit_cost']));
        }

        if ($sale['status'] !== 'voided') {
            expect($sale['status'])->toBe(match (true) {
                $saleRefunds->isEmpty() => 'completed',
                $fully => 'refunded',
                default => 'partially_refunded',
            });
        }

        foreach ($saleRefunds as $refund) {
            $lines = $refundItems->where('sale_refund_id', $refund['id']);

            expect(CarbonImmutable::parse($refund['refunded_at'])->greaterThanOrEqualTo(CarbonImmutable::parse($sale['sold_at'])))->toBeTrue()
                ->and(seedersCents($refund['amount']))->toBe($lines->sum(fn (array $l): int => seedersCents($l['amount'])))
                ->and(seedersCents($refund['cost_amount']))->toBe($lines->sum(fn (array $l): int => seedersCents($l['cost_amount'])))
                ->and($owners)->toContain($refund['user_id']);

            foreach ($lines as $line) {
                $item = $saleItems->firstWhere('id', $line['sale_item_id']);

                expect(seedersCents($line['amount']))->toBe(seedersCents($item['unit_price']) * $line['quantity']);
            }

            $returned = $lines->where('returned_to_stock', 1)->count();
            $refundMovements = $movements->where('type', 'refund')->where('reference_type', 'sale_refund')->where('reference_id', $refund['id']);

            expect($refundMovements->count())->toBe($returned);
        }
    }

    expect($numbers)->toHaveCount(count(array_unique($numbers)))
        ->and($numbers)->not->toBeEmpty();
});

test('demo seeder skips when demo data already exists', function (): void {
    seedersRunDemo();
    $counts = seedersDemoCounts();

    $output = seedersDemoOutput();

    expect(seedersDemoCounts())->toBe($counts)
        ->and($output)->toContain('already exists');
});

test('demo seeder does not seed over an existing catalogue', function (): void {
    seedersForceEnvironment('local');
    Product::factory()->create();

    seedersRun(DemoSeeder::class);

    expect(DB::table('sales')->count())->toBe(0)
        ->and(User::query()->where('email', DemoSeeder::STAFF_EMAIL)->exists())->toBeFalse();
});

test('demo seeder refuses when the demo owner email belongs to a non-owner', function (): void {
    seedersForceEnvironment('local');
    User::factory()->create(['email' => DemoSeeder::OWNER_EMAIL]);

    $output = seedersDemoOutput();

    expect(Product::query()->count())->toBe(0)
        ->and($output)->toContain('exists but is not an owner');
});

test('demo seeder does not depend on model events', function (): void {
    Model::withoutEvents(function (): void {
        seedersRunDemo(12, 3);
    });

    expect(DB::table('sales')->whereNull('number')->count())->toBe(0)
        ->and(DB::table('sales')->count())->toBeGreaterThan(0)
        ->and(User::query()->where('email', DemoSeeder::STAFF_EMAIL)->firstOrFail()->hasRole('staff'))->toBeTrue();
});

test('demo seeder works on its own and reports a summary', function (): void {
    $output = seedersDemoOutput();

    expect($output)->toContain('Demo data seeded')
        ->and($output)->toContain(DemoSeeder::STAFF_EMAIL)
        ->and(SpatieRole::query()->count())->toBe(2)
        ->and(Category::query()->count())->toBe(7)
        ->and(Product::query()->count())->toBe(200);
});

test('demo seeder clamps tiny sizes to one product and one day', function (): void {
    seedersRunDemo(0, 0);

    expect(Product::query()->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('type', 'initial')->count())->toBe(1);
});

test('demo catalogue offers enough unique products for the default size', function (): void {
    $names = collect(DemoCatalogue::all())->flatMap(fn (array $entries): array => array_column($entries, 'name'));

    expect(DemoCatalogue::size())->toBeGreaterThanOrEqual(200)
        ->and($names->count())->toBe($names->unique()->count());

    foreach (DemoCatalogue::all() as $entries) {
        foreach ($entries as $entry) {
            expect($entry['price'])->toBeGreaterThan($entry['cost']);
        }
    }
});

test('demo seeder stays valid at any time of day', function (string $time, int $days, bool $expectSales): void {
    $this->travelTo(CarbonImmutable::parse($time, 'UTC'));

    seedersRunDemo(24, $days);

    $future = DB::table('stock_movements')->where('created_at', '>', now()->addSecond()->format('Y-m-d H:i:s'))->count();

    expect(Product::query()->count())->toBe(24)
        ->and(DB::table('products')->where('quantity', '<', 0)->count())->toBe(0)
        ->and(DB::table('stock_movements')->where('quantity_after', '<', 0)->count())->toBe(0)
        ->and($future)->toBe(0)
        ->and(DB::table('sales')->count() > 0)->toBe($expectSales);
})->with([
    'midnight, a single day' => ['2026-06-10 00:00:00', 1, false],
    'early morning' => ['2026-06-10 03:00:00', 3, true],
    'just after opening' => ['2026-06-10 09:10:00', 3, true],
    'evening' => ['2026-06-10 21:30:00', 3, true],
]);
