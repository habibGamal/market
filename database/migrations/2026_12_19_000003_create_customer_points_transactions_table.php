<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_points_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('type', 40);
            $table->integer('points');
            $table->integer('balance_before');
            $table->integer('balance_after');
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->nullableMorphs('reference');
            $table->json('meta')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_id', 'created_at'], 'customer_points_tx_customer_created_idx');
            $table->index(['customer_id', 'type'], 'customer_points_tx_customer_type_idx');
            $table->index('order_id', 'customer_points_tx_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_points_transactions');
    }
};
