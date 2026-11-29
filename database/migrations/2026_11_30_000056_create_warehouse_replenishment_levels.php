<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouse_replenishment_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('minimum_stock', 14, 3)->default(0);
            $table->decimal('maximum_stock', 14, 3)->default(0);
            $table->decimal('reorder_point', 14, 3)->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'warehouse_id', 'product_id'], 'warehouse_replenishment_level_unique');
            $table->index(['company_id', 'warehouse_id', 'is_active'], 'warehouse_replenishment_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_replenishment_levels');
    }
};
