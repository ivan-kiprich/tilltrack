<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return list<string>
 */
function confirmationPropKeys(mixed $value): array
{
    if (! is_array($value)) {
        return [];
    }

    $keys = [];

    foreach ($value as $key => $child) {
        $keys[] = (string) $key;
        array_push($keys, ...confirmationPropKeys($child));
    }

    return $keys;
}

/**
 * @param  list<array{product_id: int, quantity: int}>  $lines
 * @return array{idempotency_key: string, lines: list<array{product_id: int, quantity: int}>}
 */
function salePayload(array $lines, ?string $key = null): array
{
    return ['idempotency_key' => $key ?? (string) Str::uuid(), 'lines' => $lines];
}

beforeEach(function (): void {
    $this->staff = User::factory()->staff()->create();
    $this->a = Product::factory()->create(['name' => 'Alpha', 'selling_price' => '12.50', 'purchase_price' => '8.00', 'quantity' => 10]);
    $this->b = Product::factory()->create(['name' => 'Beta', 'selling_price' => '3.99', 'purchase_price' => '1.20', 'quantity' => 5]);
});

test('staff records a sale and is redirected to the confirmation', function (): void {
    $this->actingAs($this->staff)
        ->post(route('sales.store'), salePayload([
            ['product_id' => $this->a->id, 'quantity' => 2],
            ['product_id' => $this->b->id, 'quantity' => 1],
        ]))
        ->assertRedirect(route('sales.show', Sale::query()->firstOrFail()));

    $sale = Sale::query()->firstOrFail();

    expect($sale->user_id)->toBe($this->staff->id)
        ->and($this->a->fresh()->quantity)->toBe(8)
        ->and($this->b->fresh()->quantity)->toBe(4)
        ->and(StockMovement::query()->count())->toBe(2);
});

test('invalid payloads are rejected and nothing is written', function (string $case): void {
    $line = ['product_id' => $this->a->id, 'quantity' => 1];
    $payload = salePayload([$line]);

    match ($case) {
        'empty lines' => $payload['lines'] = [],
        'quantity zero' => $payload['lines'] = [[...$line, 'quantity' => 0]],
        'quantity too large' => $payload['lines'] = [[...$line, 'quantity' => 2147483648]],
        'unknown product' => $payload['lines'] = [['product_id' => 999999, 'quantity' => 1]],
        'duplicate product' => $payload['lines'] = [$line, $line],
        'non-uuid key' => $payload['idempotency_key'] = 'nope',
        'missing key' => $payload['idempotency_key'] = null,
        '101 lines' => $payload['lines'] = array_fill(0, 101, $line),
    };

    $this->actingAs($this->staff)
        ->post(route('sales.store'), $payload)
        ->assertSessionHasErrors();

    expect(Sale::query()->count())->toBe(0)
        ->and($this->a->fresh()->quantity)->toBe(10);
})->with(['empty lines', 'quantity zero', 'quantity too large', 'unknown product', 'duplicate product', 'non-uuid key', 'missing key', '101 lines']);

test('an archived product is rejected', function (): void {
    $this->a->delete();

    $this->actingAs($this->staff)
        ->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 1]]))
        ->assertSessionHasErrors('lines.0.product_id');

    expect(Sale::query()->count())->toBe(0);
});

test('short stock is reported on the right line without leaking cost', function (): void {
    $response = $this->actingAs($this->staff)
        ->post(route('sales.store'), salePayload([
            ['product_id' => $this->a->id, 'quantity' => 1],
            ['product_id' => $this->b->id, 'quantity' => 6],
        ]));

    $response->assertSessionHasErrors(['lines.1.quantity' => 'Not enough stock for "Beta": only 5 available.']);

    expect(Sale::query()->count())->toBe(0)
        ->and($this->b->fresh()->quantity)->toBe(5)
        ->and(json_encode(session()->all()))->not->toContain('purchase_price');
});

test('a double submit records one sale', function (): void {
    $payload = salePayload([['product_id' => $this->a->id, 'quantity' => 2]]);

    $first = $this->actingAs($this->staff)->post(route('sales.store'), $payload);
    $second = $this->actingAs($this->staff)->post(route('sales.store'), $payload);

    expect(Sale::query()->count())->toBe(1)
        ->and($this->a->fresh()->quantity)->toBe(8);
    $first->assertRedirect(route('sales.show', Sale::query()->firstOrFail()));
    $second->assertRedirect(route('sales.show', Sale::query()->firstOrFail()));
});

test('an uppercase key matches its lowercase twin', function (): void {
    $key = (string) Str::uuid();
    $lines = [['product_id' => $this->a->id, 'quantity' => 1]];

    $this->actingAs($this->staff)->post(route('sales.store'), salePayload($lines, strtoupper($key)));
    $this->actingAs($this->staff)->post(route('sales.store'), salePayload($lines, $key))
        ->assertRedirect();

    expect(Sale::query()->count())->toBe(1);
});

test('a replay with a different cart is refused', function (): void {
    $key = (string) Str::uuid();

    $this->actingAs($this->staff)->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 1]], $key));
    $this->actingAs($this->staff)->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 2]], $key))
        ->assertSessionHasErrors('idempotency_key');

    expect(Sale::query()->count())->toBe(1)
        ->and($this->a->fresh()->quantity)->toBe(9);
});

test('a replay by another user is refused', function (string $role): void {
    $key = (string) Str::uuid();
    $lines = [['product_id' => $this->a->id, 'quantity' => 1]];

    $this->actingAs($this->staff)->post(route('sales.store'), salePayload($lines, $key));
    $this->actingAs(User::factory()->{$role}()->create())
        ->post(route('sales.store'), salePayload($lines, $key))
        ->assertSessionHasErrors('idempotency_key');

    expect(Sale::query()->count())->toBe(1);
})->with(['staff', 'owner']);

test('a replay after the last unit was sold returns the original sale', function (): void {
    $key = (string) Str::uuid();
    $lines = [['product_id' => $this->b->id, 'quantity' => 5]];

    $this->actingAs($this->staff)->post(route('sales.store'), salePayload($lines, $key));
    $this->actingAs($this->staff)->post(route('sales.store'), salePayload($lines, $key))
        ->assertRedirect(route('sales.show', Sale::query()->firstOrFail()));

    expect(Sale::query()->count())->toBe(1);
});

test('client supplied prices and owners are ignored', function (): void {
    $payload = salePayload([['product_id' => $this->a->id, 'quantity' => 1, 'unit_price' => '0.01']]);
    $payload['total_amount'] = '0.01';
    $payload['user_id'] = 999;

    $this->actingAs($this->staff)->post(route('sales.store'), $payload)->assertRedirect();

    $sale = Sale::query()->with('items')->firstOrFail();

    expect($sale->items->first()->unit_price)->toBe('12.50')
        ->and($sale->user_id)->toBe($this->staff->id);
});

test('staff confirmation hides cost and profit', function (): void {
    $this->actingAs($this->staff)->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 2]]));
    $sale = Sale::query()->firstOrFail();

    $this->get(route('sales.show', $sale))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->component('sales/show')
                ->where('sale.total_amount', '25.00')
                ->where('sale.lines.0.product_name', 'Alpha');

            $keys = confirmationPropKeys($page->toArray()['props']['sale']);

            expect($keys)->not->toContain('profit', 'total_cost', 'unit_cost', 'line_cost', 'purchase_price');
        });
});

test('owner confirmation includes profit', function (): void {
    $this->actingAs($this->staff)->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 2]]));
    $sale = Sale::query()->firstOrFail();

    $this->actingAs(User::factory()->owner()->create())
        ->get(route('sales.show', $sale))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('sale.profit', '9.00'));
});

test('staff can only open their own confirmations', function (): void {
    $this->actingAs($this->staff)->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 1]]));
    $sale = Sale::query()->firstOrFail();

    $this->get(route('sales.show', $sale))->assertOk();
    $this->actingAs(User::factory()->staff()->create())->get(route('sales.show', $sale))->assertForbidden();
});

test('guests are sent to login and role-less users are forbidden', function (): void {
    $this->post(route('sales.store'), salePayload([]))->assertRedirect(route('login'));
    $this->get('/sales/1/done')->assertRedirect(route('login'));

    $roleless = User::factory()->create();
    $this->actingAs($roleless)->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 1]]))->assertForbidden();
});

test('a non-numeric sale id is a 404', function (): void {
    $this->actingAs($this->staff)->get('/sales/abc/done')->assertNotFound();
});

test('each visit to the new sale page gets a fresh key', function (): void {
    $this->actingAs($this->staff);
    $keys = [];

    foreach ([1, 2] as $_) {
        $this->get(route('sales.create'))->assertInertia(function (Assert $page) use (&$keys): void {
            $keys[] = $page->toArray()['props']['idempotencyKey'];
        });
    }

    expect($keys[0])->not->toBe($keys[1]);
});

test('the new sale page encrypts its history', function (): void {
    $response = $this->actingAs($this->staff)->get(route('sales.create'))->assertOk();

    expect($response->viewData('page')['encryptHistory'])->toBeTrue();
});

test('a successful sale clears the client history on the confirmation page', function (): void {
    $this->actingAs($this->staff)
        ->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 1]]))
        ->assertRedirect();

    $response = $this->actingAs($this->staff)->get(route('sales.show', Sale::query()->firstOrFail()))->assertOk();

    expect($response->viewData('page')['clearHistory'])->toBeTrue();
});

test('a rejected sale does not clear the client history', function (): void {
    $key = (string) Str::uuid();
    $this->actingAs($this->staff)
        ->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 1]], $key))
        ->assertRedirect();
    $this->flushSession();

    $this->actingAs($this->staff)
        ->post(route('sales.store'), salePayload([['product_id' => $this->a->id, 'quantity' => 2]], $key))
        ->assertSessionHasErrors();

    expect(session()->has('inertia.clear_history'))->toBeFalse();
});
