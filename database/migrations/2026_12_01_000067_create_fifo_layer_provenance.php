<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_cost_layer_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_movement_id')->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('inventory_cost_layer_id')->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->string('direction', 8);
            $table->unsignedSmallInteger('allocation_sequence')->default(1);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('cost_value', 16, 4);
            $table->foreignId('source_stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->foreignId('source_inventory_cost_layer_id')->nullable()->constrained('inventory_cost_layers')->nullOnDelete();
            $table->timestamps();
            $table->unique(['stock_movement_id', 'inventory_cost_layer_id', 'direction'], 'inventory_cost_layer_movement_unique');
            $table->index(['company_id', 'stock_movement_id', 'direction'], 'inventory_cost_layer_movement_scope_idx');
            $table->index(['source_stock_movement_id', 'source_inventory_cost_layer_id'], 'inventory_cost_layer_movement_source_idx');
        });

        Schema::create('customer_sales_return_fifo_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_sales_return_line_id')->constrained('customer_sales_return_lines')->cascadeOnDelete();
            $table->foreignId('source_stock_movement_id')->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('source_inventory_cost_layer_id')->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('cost_value', 16, 4);
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->timestamps();
            $table->unique(
                ['customer_sales_return_line_id', 'source_stock_movement_id', 'source_inventory_cost_layer_id'],
                'customer_sales_return_fifo_source_unique'
            );
            $table->index(['company_id', 'source_stock_movement_id', 'source_inventory_cost_layer_id'], 'customer_sales_return_fifo_reservation_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_sales_return_fifo_allocations');
        Schema::dropIfExists('inventory_cost_layer_movements');
    }
};
