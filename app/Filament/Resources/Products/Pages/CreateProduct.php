<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Actions\Products\SaveProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $actor */
        $actor = Auth::user();

        try {
            return app(SaveProduct::class)->handle($actor, null, [
                'category_id' => (int) $data['category_id'],
                'name' => (string) $data['name'],
                'sku' => isset($data['sku']) ? (string) $data['sku'] : null,
                'purchase_price' => (string) $data['purchase_price'],
                'selling_price' => (string) $data['selling_price'],
                'low_stock_threshold' => isset($data['low_stock_threshold']) && $data['low_stock_threshold'] !== '' ? (int) $data['low_stock_threshold'] : null,
            ], (int) ($data['initial_quantity'] ?? 0));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => ['data.'.$key => $messages])->all(),
            );
        }
    }
}
