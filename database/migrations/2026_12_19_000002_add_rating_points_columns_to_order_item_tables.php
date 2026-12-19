<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('points_percent', 5, 2)->nullable()->after('profit');
            $table->integer('earned_points')->nullable()->after('points_percent');
        });

        Schema::table('cancelled_order_items', function (Blueprint $table) {
            $table->decimal('points_percent', 5, 2)->nullable()->after('profit');
            $table->integer('deducted_points')->default(0)->after('points_percent');
        });

        Schema::table('return_order_items', function (Blueprint $table) {
            $table->decimal('points_percent', 5, 2)->nullable()->after('profit');
            $table->integer('deducted_points')->default(0)->after('points_percent');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['points_percent', 'earned_points']);
        });

        Schema::table('cancelled_order_items', function (Blueprint $table) {
            $table->dropColumn(['points_percent', 'deducted_points']);
        });

        Schema::table('return_order_items', function (Blueprint $table) {
            $table->dropColumn(['points_percent', 'deducted_points']);
        });
    }
};
