<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

final class ProductLookupRequest extends FormRequest
{
    private const int MAX_SEARCH_LENGTH = 100;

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

    /**
     * The trimmed, length-capped search term, or null when absent or blank.
     */
    public function search(): ?string
    {
        $value = $this->query('search');

        if (! is_string($value)) {
            return null;
        }

        $value = mb_substr(mb_trim($value), 0, self::MAX_SEARCH_LENGTH);

        return $value === '' ? null : $value;
    }

    /**
     * The category to filter by, or null when absent, malformed or no longer existing.
     */
    public function category(): ?Category
    {
        $value = $this->query('category');

        if (! is_string($value) || ! ctype_digit($value) || (int) $value < 1) {
            return null;
        }

        return Category::query()->find((int) $value);
    }
}
