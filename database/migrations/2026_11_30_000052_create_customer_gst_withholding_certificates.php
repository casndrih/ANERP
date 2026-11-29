<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_gst_withholding_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_invoice_id')->constrained('customer_invoices')->restrictOnDelete();
            $table->string('certificate_number', 120);
            $table->date('withholding_date');
            $table->decimal('withheld_amount', 14, 2);
            $table->string('evidence_reference', 255);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'certificate_number'], 'customer_gst_withholding_certificate_unique');
            $table->index(['company_id', 'withholding_date', 'status'], 'customer_gst_withholding_period_idx');
            $table->index(['customer_invoice_id', 'status'], 'customer_gst_withholding_invoice_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_gst_withholding_certificates');
    }
};
