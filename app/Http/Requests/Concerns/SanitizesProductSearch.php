<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\Category;

/**
 * Sanitizes the `search` and `category` query inputs shared by the product lookup requests.
 */
trait SanitizesProductSearch
{
    /**
     * The trimmed, length-capped search term, or null when absent or blank.
     */
    public function search(): ?string
    {
        $value = $this->query('search');

        if (! is_string($value)) {
            return null;
        }

        $value = mb_substr(mb_trim($value), 0, 100);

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
