<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_debit_notes', function (Blueprint $table) {
            $table->foreignId('sales_dispatch_id')->nullable()->after('customer_invoice_id')
                ->constrained('sales_dispatches')->nullOnDelete();
            $table->unique('sales_dispatch_id', 'customer_debit_notes_sales_dispatch_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_debit_notes', function (Blueprint $table) {
            $table->dropUnique('customer_debit_notes_sales_dispatch_unique');
            $table->dropConstrainedForeignId('sales_dispatch_id');
        });
    }
};
