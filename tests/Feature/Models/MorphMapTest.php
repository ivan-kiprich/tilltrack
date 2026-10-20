<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\StockReceipt;
use App\Models\User;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

test('the morph map is enforced with the expected aliases', function (): void {
    expect(Relation::requiresMorphMap())->toBeTrue()
        ->and(Relation::morphMap())->toBe([
            'user' => User::class,
            'product' => Product::class,
            'category' => Category::class,
            'stock_receipt' => StockReceipt::class,
            'sale' => Sale::class,
            'sale_refund' => SaleRefund::class,
        ]);
});

test('an unmapped model has no morph class', function (): void {
    expect(fn () => (new class extends Model {})->getMorphClass())
        ->toThrow(ClassMorphViolationException::class);
});

test('roles are stored with the user alias', function (): void {
    $user = User::factory()->owner()->create();

    $this->assertDatabaseHas('model_has_roles', ['model_id' => $user->id, 'model_type' => 'user']);
    expect($user->isOwner())->toBeTrue();
});

describe('alias data migration', function (): void {
    function aliasMigration(): Migration
    {
        return require database_path('migrations/2026_10_20_220149_convert_model_morph_types_to_aliases.php');
    }

    test('it converts legacy class names to aliases and back', function (): void {
        DB::table('model_has_roles')->insert([
            'role_id' => DB::table('roles')->insertGetId([
                'name' => 'legacy', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(),
            ]),
            'model_type' => 'App\\Models\\User',
            'model_id' => 99,
        ]);
        DB::table('activity_log')->insert([
            'subject_type' => 'App\\Models\\Product', 'subject_id' => 1,
            'causer_type' => 'App\\Models\\User', 'causer_id' => 2, 'description' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        aliasMigration()->up();
        aliasMigration()->up();

        $this->assertDatabaseHas('model_has_roles', ['model_id' => 99, 'model_type' => 'user']);
        $this->assertDatabaseHas('activity_log', ['subject_type' => 'product', 'causer_type' => 'user']);

        aliasMigration()->down();

        $this->assertDatabaseHas('model_has_roles', ['model_id' => 99, 'model_type' => 'App\\Models\\User']);
        $this->assertDatabaseHas('activity_log', ['subject_type' => 'App\\Models\\Product']);
    });
});
