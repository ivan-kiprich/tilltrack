<?php

declare(strict_types=1);

namespace App\Enums;

enum ProductImportField: string
{
    case Name = 'name';
    case Category = 'category';
    case PurchasePrice = 'purchase_price';
    case SellingPrice = 'selling_price';
    case Quantity = 'quantity';
    case Sku = 'sku';
    case LowStockThreshold = 'low_stock_threshold';

    /**
     * Get the human-readable label for the field.
     */
    public function label(): string
    {
        return match ($this) {
            self::Name => 'Name',
            self::Category => 'Category',
            self::PurchasePrice => 'Purchase price',
            self::SellingPrice => 'Selling price',
            self::Quantity => 'Quantity',
            self::Sku => 'SKU',
            self::LowStockThreshold => 'Low stock threshold',
        };
    }

    /**
     * Whether the column must be mapped for the import to run.
     */
    public function isRequired(): bool
    {
        return match ($this) {
            self::Sku, self::LowStockThreshold => false,
            default => true,
        };
    }

    /**
     * The header row of the downloadable template, which is also the failed-rows CSV header.
     *
     * @return list<string>
     */
    public static function templateHeaders(): array
    {
        return array_map(fn (self $field): string => $field->value, self::cases());
    }

    /**
     * Guess the field for a file header, ignoring case, spaces, underscores and hyphens.
     */
    public static function guessFor(string $header): ?self
    {
        $needle = self::normalise($header);

        foreach (self::cases() as $field) {
            if (self::normalise($field->value) === $needle) {
                return $field;
            }
        }

        return null;
    }

    private static function normalise(string $value): string
    {
        return (string) preg_replace('/[\s_\-]+/u', '', mb_strtolower(mb_trim($value)));
    }
}
