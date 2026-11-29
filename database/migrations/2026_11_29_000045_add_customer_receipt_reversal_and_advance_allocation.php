<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason',500)->nullable();
        });
        Schema::table('customer_receipt_allocations', function (Blueprint $table) {
            $table->dropUnique('customer_receipt_invoice_unique');
            $table->index(['customer_receipt_id','customer_invoice_id'],'customer_receipt_invoice_lookup_idx');
            $table->foreignId('settlement_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamp('settled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_receipt_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('settlement_journal_entry_id');
            $table->dropColumn('settled_at');
            $table->dropIndex('customer_receipt_invoice_lookup_idx');
            $table->unique(['customer_receipt_id','customer_invoice_id'],'customer_receipt_invoice_unique');
        });
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reversal_journal_entry_id');
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropColumn(['reversed_at','reversal_reason']);
        });
    }
};
