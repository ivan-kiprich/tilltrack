<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\SanitizesProductSearch;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

final class ProductLookupRequest extends FormRequest
{
    use SanitizesProductSearch;

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Product::class) ?? false;
    }

    /**
     * Lookup input is sanitized rather than validated, so bad values never redirect.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
