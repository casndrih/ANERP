<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pos_transactions', function (Blueprint $table) {
            $table->string('eftpos_provider_reference', 120)->nullable()->after('eftpos_authorization_code');
            $table->string('eftpos_provider_status', 32)->nullable()->after('eftpos_provider_reference');
            $table->timestamp('eftpos_provider_event_at')->nullable()->after('eftpos_provider_status');
            $table->index(['company_id', 'eftpos_provider', 'eftpos_provider_status'], 'pos_eftpos_provider_status_idx');
        });

        Schema::create('pos_eftpos_provider_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 80);
            $table->string('event_id', 160);
            $table->foreignId('pos_transaction_id')->nullable()->constrained('pos_transactions')->nullOnDelete();
            $table->string('transaction_number', 80);
            $table->string('event_type', 48);
            $table->string('provider_reference', 120)->nullable();
            $table->string('event_status', 32);
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->char('payload_sha256', 64);
            $table->boolean('signature_verified')->default(false);
            $table->string('processing_status', 24)->default('received');
            $table->string('processing_message', 255)->nullable();
            $table->timestamp('provider_occurred_at')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id'], 'pos_eftpos_provider_event_unique');
            $table->index(['transaction_number', 'received_at'], 'pos_eftpos_event_tx_idx');
            $table->index(['processing_status', 'received_at'], 'pos_eftpos_event_queue_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_eftpos_provider_events');
        Schema::table('pos_transactions', function (Blueprint $table) {
            $table->dropIndex('pos_eftpos_provider_status_idx');
            $table->dropColumn(['eftpos_provider_reference', 'eftpos_provider_status', 'eftpos_provider_event_at']);
        });
    }
};
