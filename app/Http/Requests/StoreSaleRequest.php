<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Actions\Sales\RecordSale;
use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreSaleRequest extends FormRequest
{
    /** Largest number of lines one sale may have. */
    public const int MAX_LINES = 100;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Sale::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $key = $this->input('idempotency_key');

        if (is_string($key)) {
            $this->merge(['idempotency_key' => strtolower($key)]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*' => ['required', 'array'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.RecordSale::MAX_LINE_QUANTITY],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $quantity = 'The quantity must be between 1 and '.number_format(RecordSale::MAX_LINE_QUANTITY).'.';
        $expired = 'This sale form has expired. Reload the page and try again.';

        return [
            'lines.required' => 'Add at least one product.',
            'lines.array' => 'Add at least one product.',
            'lines.list' => 'Add at least one product.',
            'lines.min' => 'Add at least one product.',
            'lines.max' => 'A sale can have at most '.self::MAX_LINES.' lines.',
            'lines.*.product_id.exists' => 'This product is archived or no longer exists. Remove it from the cart.',
            'lines.*.product_id.distinct' => 'This product is already in the cart.',
            'lines.*.product_id.required' => 'This product is archived or no longer exists. Remove it from the cart.',
            'lines.*.product_id.integer' => 'This product is archived or no longer exists. Remove it from the cart.',
            'lines.*.quantity.required' => $quantity,
            'lines.*.quantity.integer' => $quantity,
            'lines.*.quantity.min' => $quantity,
            'lines.*.quantity.max' => $quantity,
            'idempotency_key.required' => $expired,
            'idempotency_key.string' => $expired,
            'idempotency_key.uuid' => $expired,
        ];
    }

    /**
     * @return list<array{product_id: int, quantity: int}>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ((array) $this->input('lines', []) as $line) {
            $lines[] = [
                'product_id' => (int) $line['product_id'],
                'quantity' => (int) $line['quantity'],
            ];
        }

        return $lines;
    }

    public function idempotencyKey(): string
    {
        return (string) $this->input('idempotency_key');
    }
}
