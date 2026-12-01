<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_order_bin_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sales_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_order_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('reserved_quantity', 14, 3);
            $table->decimal('picked_quantity', 14, 3)->default(0);
            $table->string('status', 20)->default('reserved');
            $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('allocated_at');
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->unique(['sales_order_line_id', 'warehouse_bin_id'], 'sales_order_bin_allocation_unique');
            $table->index(['company_id', 'warehouse_id', 'product_id', 'status'], 'sales_bin_alloc_scope_idx');
            $table->index(['warehouse_bin_id', 'status'], 'sales_bin_alloc_bin_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_bin_allocations');
    }
};
