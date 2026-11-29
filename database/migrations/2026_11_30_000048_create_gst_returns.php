<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('gst_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('scope_key', 40);
            $table->date('period_from'); $table->date('period_to');
            $table->string('frequency', 12); $table->date('due_date');
            $table->decimal('output_gst', 14, 2)->default(0); $table->decimal('input_gst', 14, 2)->default(0);
            $table->decimal('section65a_credit', 14, 2)->default(0);
            $table->string('section65a_reference', 120)->nullable(); $table->decimal('net_payable', 14, 2)->default(0);
            $table->decimal('ledger_output_gst', 14, 2)->default(0); $table->decimal('ledger_input_gst', 14, 2)->default(0);
            $table->decimal('output_difference', 14, 2)->default(0); $table->decimal('input_difference', 14, 2)->default(0);
            $table->string('reconciliation_status', 20)->default('mismatch');
            $table->longText('supporting_schedule'); $table->longText('summary_snapshot');
            $table->string('status', 20)->default('draft'); $table->string('filing_reference', 120)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('filed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable(); $table->timestamp('filed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'scope_key', 'period_from', 'period_to'], 'gst_returns_company_scope_period_unique');
            $table->index(['company_id', 'status', 'due_date'], 'gst_returns_status_due_idx');
        });
    }
    public function down(): void { Schema::dropIfExists('gst_returns'); }
};
