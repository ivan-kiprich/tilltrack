<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legacy class name => morph alias.
     *
     * @var array<string, string>
     */
    private const array ALIASES = [
        'App\\Models\\User' => 'user',
        'App\\Models\\Product' => 'product',
        'App\\Models\\Category' => 'category',
    ];

    /**
     * Columns holding morph types: table => columns.
     *
     * @var array<string, list<string>>
     */
    private const array COLUMNS = [
        'model_has_roles' => ['model_type'],
        'model_has_permissions' => ['model_type'],
        'activity_log' => ['subject_type', 'causer_type'],
        'notifications' => ['notifiable_type'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->convert(self::ALIASES);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->convert(array_flip(self::ALIASES));
    }

    /**
     * @param  array<string, string>  $map
     */
    private function convert(array $map): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                foreach ($map as $from => $to) {
                    DB::table($table)->where($column, $from)->update([$column => $to]);
                }
            }
        }
    }
};
