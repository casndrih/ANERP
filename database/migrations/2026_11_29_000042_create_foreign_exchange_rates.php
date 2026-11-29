<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('foreign_exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->char('base_currency', 3)->default('PGK');
            $table->char('quote_currency', 3);
            $table->decimal('rate', 20, 10);
            $table->date('effective_date');
            $table->string('source', 160);
            $table->string('status', 16)->default('pending');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'base_currency', 'quote_currency', 'effective_date'], 'fx_rate_company_currency_date_unique');
            $table->index(['company_id', 'quote_currency', 'status', 'effective_date'], 'fx_rate_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('foreign_exchange_rates');
    }
};
