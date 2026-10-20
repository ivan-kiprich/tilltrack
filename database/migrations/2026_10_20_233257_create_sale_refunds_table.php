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
        Schema::create('sale_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')
                ->index()
                ->constrained()
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->index()
                ->constrained()
                ->restrictOnDelete();
            $table->string('reason', 255);
            $table->decimal('amount', 10, 2);
            $table->decimal('cost_amount', 10, 2);
            $table->dateTime('refunded_at')->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sale_refunds');
    }
};
