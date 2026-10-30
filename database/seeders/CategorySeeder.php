<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * Creates the default root categories, matched by name. Idempotent and production-safe.
 *
 * Re-running restores a default category that was deleted or renamed; other categories are untouched.
 */
final class CategorySeeder extends Seeder
{
    /**
     * @var list<string>
     */
    public const array NAMES = [
        'Chargers',
        'Cables',
        'Covers',
        'Earphones',
        'Screen Protectors',
        'Power Banks',
        'Accessories',
    ];

    public function run(): void
    {
        foreach (self::NAMES as $name) {
            Category::query()->firstOrCreate(['name' => $name]);
        }
    }
}
