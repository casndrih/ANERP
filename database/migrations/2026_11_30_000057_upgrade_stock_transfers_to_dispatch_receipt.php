<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('to_warehouse_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity',14,3)->nullable();
            $table->decimal('unit_cost',14,4)->nullable();
            $table->decimal('received_quantity',14,3)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('discrepancy_notes')->nullable();
            $table->index(['company_id','status','created_at'],'stock_transfer_status_scope_index');
        });
    }
    public function down(): void {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropIndex('stock_transfer_status_scope_index');
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('dispatched_by');
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn(['quantity','unit_cost','received_quantity','dispatched_at','received_at','discrepancy_notes']);
        });
    }
};
