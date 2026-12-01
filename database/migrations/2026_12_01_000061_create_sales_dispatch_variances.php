<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_dispatch_variances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sales_dispatch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_dispatch_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_order_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_bin_id')->nullable()->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('quarantine_bin_id')->nullable()->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('stock_quarantine_case_id')->nullable()->constrained('stock_quarantine_cases')->restrictOnDelete();
            $table->foreignId('customer_credit_note_id')->nullable()->constrained('customer_credit_notes')->restrictOnDelete();
            $table->string('variance_type', 20);
            $table->decimal('quantity', 14, 3);
            $table->decimal('original_line_quantity', 14, 3);
            $table->decimal('revised_line_quantity', 14, 3)->nullable();
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'sales_dispatch_id', 'status'], 'sales_dispatch_variance_status_idx');
            $table->index(['sales_order_line_id', 'source_bin_id', 'status'], 'sales_dispatch_variance_line_bin_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_dispatch_variances');
    }
};
