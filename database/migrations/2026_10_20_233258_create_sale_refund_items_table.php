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
        Schema::create('sale_refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_refund_id')
                ->index()
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('sale_item_id')
                ->index()
                ->constrained()
                ->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('amount', 10, 2);
            $table->decimal('cost_amount', 10, 2);
            $table->boolean('returned_to_stock')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sale_refund_items');
    }
};
