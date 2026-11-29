<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales_dispatch_pick_scans', function (Blueprint $table) {
            $table->foreignId('warehouse_bin_id')->nullable()->after('product_id')->constrained('warehouse_bins')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_dispatch_pick_scans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warehouse_bin_id');
        });
    }
};
