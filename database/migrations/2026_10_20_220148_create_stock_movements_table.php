<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')
                ->constrained()
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->index()
                ->constrained()
                ->nullOnDelete();
            $table->string('type', 20)->comment('initial, stock_in, sale, void, refund, adjustment, import');
            $table->integer('quantity_change');
            $table->unsignedInteger('quantity_after');
            $table->string('reason', 30)->nullable()->comment('damaged, lost_stolen, count_correction, other');
            $table->string('note', 255)->nullable();
            $table->nullableMorphs('reference');
            $table->timestamps();

            $table->index(['product_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
