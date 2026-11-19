<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\SanitizesProductSearch;
use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;

final class SaleProductSearchRequest extends FormRequest
{
    use SanitizesProductSearch;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Sale::class) ?? false;
    }

    /**
     * Search input is sanitized rather than validated, so bad values never produce a 422.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
