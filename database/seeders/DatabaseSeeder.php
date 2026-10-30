<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds roles, the first Owner and default categories; adds demo data in the local environment only.
 *
 * Deliberately does not use WithoutModelEvents so the result is identical to running each seeder with `--class`.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            OwnerSeeder::class,
            CategorySeeder::class,
        ]);

        if (app()->isLocal()) {
            $this->call(DemoSeeder::class);
        }
    }
}
