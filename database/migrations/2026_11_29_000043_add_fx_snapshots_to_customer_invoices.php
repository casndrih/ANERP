<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_invoices', function (Blueprint $table) {
            $table->decimal('currency_amount', 14, 2)->default(0)->after('currency');
            $table->decimal('exchange_rate', 20, 10)->default(1)->after('currency_amount');
            $table->foreignId('fx_rate_id')->nullable()->after('exchange_rate')->constrained('foreign_exchange_rates')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fx_rate_id');
            $table->dropColumn(['currency_amount', 'exchange_rate']);
        });
    }
};
