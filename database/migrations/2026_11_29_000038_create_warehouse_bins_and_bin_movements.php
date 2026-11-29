<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouse_bins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('barcode', 120);
            $table->string('name', 160)->nullable();
            $table->string('zone', 40)->nullable();
            $table->string('aisle', 40)->nullable();
            $table->string('rack', 40)->nullable();
            $table->string('shelf', 40)->nullable();
            $table->string('bin_type', 20)->default('pick');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['warehouse_id', 'code']);
            $table->unique(['company_id', 'barcode']);
            $table->index(['company_id', 'warehouse_id', 'is_active']);
        });

        Schema::create('stock_bin_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('movement_type', 24);
            $table->decimal('quantity', 14, 3);
            $table->string('reference_type', 60)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['company_id', 'warehouse_id', 'product_id', 'warehouse_bin_id']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_bin_movements');
        Schema::dropIfExists('warehouse_bins');
    }
};
