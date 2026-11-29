<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('statement_reminders_enabled')->default(false);
            $table->unsignedSmallInteger('statement_reminder_interval_days')->default(7);
        });

        Schema::create('customer_statement_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->date('reminder_date');
            $table->string('recipient_email', 255);
            $table->unsignedInteger('overdue_invoice_count')->default(0);
            $table->decimal('overdue_amount', 14, 2)->default(0);
            $table->string('status', 20)->default('pending');
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'customer_id', 'reminder_date'], 'customer_statement_reminder_daily_unique');
            $table->index(['company_id', 'customer_id', 'sent_at'], 'customer_statement_reminder_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_statement_reminders');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['statement_reminders_enabled', 'statement_reminder_interval_days']);
        });
    }
};
