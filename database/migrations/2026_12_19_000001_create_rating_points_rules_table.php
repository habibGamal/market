<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rating_points_rules', function (Blueprint $table) {
            $table->id();
            $table->string('ruleable_type');
            $table->unsignedBigInteger('ruleable_id');
            $table->decimal('points_percent', 5, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['ruleable_type', 'ruleable_id'], 'rating_points_rules_ruleable_unique');
            $table->index(['is_active', 'starts_at', 'ends_at'], 'rating_points_rules_active_window_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rating_points_rules');
    }
};
