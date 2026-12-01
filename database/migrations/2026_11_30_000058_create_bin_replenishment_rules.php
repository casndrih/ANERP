<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('bin_replenishment_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('pick_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('reserve_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->decimal('minimum_quantity', 14, 3)->default(0);
            $table->decimal('maximum_quantity', 14, 3);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'pick_bin_id', 'product_id'], 'bin_replenishment_rule_unique');
            $table->index(['company_id', 'warehouse_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bin_replenishment_rules');
    }
};
