<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pos_eftpos_reversal_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('pos_transaction_id')->constrained('pos_transactions')->restrictOnDelete();
            $table->foreignId('pos_eftpos_settlement_id')->constrained('pos_eftpos_settlements')->restrictOnDelete();
            $table->foreignId('provider_event_id')->unique()->constrained('pos_eftpos_provider_events')->restrictOnDelete();
            $table->string('provider_name', 80);
            $table->string('provider_reference', 120)->nullable();
            $table->string('case_reference', 120);
            $table->string('reason_code', 80)->nullable();
            $table->string('reason', 500);
            $table->string('evidence_reference', 500)->nullable();
            $table->date('chargeback_date');
            $table->decimal('amount', 14, 2);
            $table->decimal('provider_fee', 14, 2)->default(0);
            $table->string('currency', 3)->default('PGK');
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained('bank_transactions')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'case_reference'], 'pos_eftpos_reversal_case_ref_unique');
            $table->index(['company_id', 'branch_id', 'status', 'chargeback_date'], 'pos_eftpos_reversal_scope_idx');
            $table->index(['pos_transaction_id', 'status'], 'pos_eftpos_reversal_tx_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_eftpos_reversal_cases');
    }
};
