<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->decimal('currency_amount',14,2)->default(0);
            $table->decimal('exchange_rate',20,10)->default(1);
            $table->foreignId('fx_rate_id')->nullable()->constrained('foreign_exchange_rates')->restrictOnDelete();
        });
        Schema::table('customer_receipt_allocations', function (Blueprint $table) {
            $table->decimal('currency_amount',14,2)->default(0);
            $table->decimal('receipt_base_amount',14,2)->default(0);
            $table->decimal('fx_difference',14,2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('customer_receipt_allocations', function (Blueprint $table) {
            $table->dropColumn(['currency_amount','receipt_base_amount','fx_difference']);
        });
        Schema::table('customer_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fx_rate_id');
            $table->dropColumn(['currency_amount','exchange_rate']);
        });
    }
};
