<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pos_transactions', function (Blueprint $table) {
            $table->string('eftpos_provider', 80)->nullable()->after('reference');
            $table->string('eftpos_terminal_id', 80)->nullable()->after('eftpos_provider');
            $table->string('eftpos_authorization_code', 120)->nullable()->after('eftpos_terminal_id');
            $table->index(['company_id', 'payment_method', 'status'], 'pos_eftpos_tx_lookup_idx');
        });

        Schema::create('pos_eftpos_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('destination_bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->string('provider_name', 80);
            $table->string('settlement_reference', 120);
            $table->date('settlement_date');
            $table->decimal('gross_amount', 14, 2);
            $table->decimal('fee_amount', 14, 2)->default(0);
            $table->decimal('net_amount', 14, 2);
            $table->string('status', 20)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('bank_transaction_id')->nullable()->unique()->constrained('bank_transactions')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'provider_name', 'settlement_reference'], 'pos_eftpos_settlement_provider_ref_unique');
            $table->index(['company_id', 'branch_id', 'status', 'settlement_date'], 'pos_eftpos_settlement_scope_idx');
        });

        Schema::create('pos_eftpos_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_eftpos_settlement_id')->constrained('pos_eftpos_settlements')->cascadeOnDelete();
            $table->foreignId('pos_transaction_id')->constrained('pos_transactions')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamps();
            $table->unique(['pos_eftpos_settlement_id', 'pos_transaction_id'], 'pos_eftpos_settlement_tx_pair_unique');
            $table->index('pos_transaction_id', 'pos_eftpos_settlement_tx_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_eftpos_settlement_lines');
        Schema::dropIfExists('pos_eftpos_settlements');
        Schema::table('pos_transactions', function (Blueprint $table) {
            $table->dropIndex('pos_eftpos_tx_lookup_idx');
            $table->dropColumn(['eftpos_provider', 'eftpos_terminal_id', 'eftpos_authorization_code']);
        });
    }
};
