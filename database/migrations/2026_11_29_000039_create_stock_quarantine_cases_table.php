<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_quarantine_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('quarantine_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->string('case_number', 40)->unique();
            $table->decimal('quantity', 14, 3);
            $table->text('reason');
            $table->string('status', 20)->default('open');
            $table->text('resolution_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'warehouse_id', 'status']);
        });
    }
    public function down(): void { Schema::dropIfExists('stock_quarantine_cases'); }
};
