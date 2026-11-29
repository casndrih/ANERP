<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->string('dispatch_number', 80);
            $table->string('status', 20)->default('prepared');
            $table->string('carrier_name', 160)->nullable();
            $table->string('vehicle_reference', 100)->nullable();
            $table->text('dispatch_notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->string('received_by', 160)->nullable();
            $table->string('pod_reference', 255)->nullable();
            $table->text('pod_notes')->nullable();
            $table->foreignId('pod_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'dispatch_number'], 'sales_dispatch_company_number_unique');
            $table->index(['company_id', 'branch_id', 'status'], 'sales_dispatch_scope_status_idx');
        });

        Schema::create('sales_dispatch_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_dispatch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_order_line_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 14, 3);
            $table->timestamps();
            $table->unique(['sales_dispatch_id', 'sales_order_line_id'], 'sales_dispatch_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_dispatch_lines');
        Schema::dropIfExists('sales_dispatches');
    }
};
