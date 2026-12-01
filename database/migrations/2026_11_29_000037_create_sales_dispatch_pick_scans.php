<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales_dispatch_lines', function (Blueprint $table) {
            $table->decimal('picked_quantity', 14, 3)->default(0)->after('quantity');
        });

        Schema::create('sales_dispatch_pick_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_dispatch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_dispatch_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('scan_code', 120);
            $table->decimal('quantity', 14, 3);
            $table->foreignId('scanned_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('scanned_at');
            $table->timestamps();
            $table->index(['sales_dispatch_id', 'scanned_at'], 'sales_dispatch_scan_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_dispatch_pick_scans');
        Schema::table('sales_dispatch_lines', function (Blueprint $table) {
            $table->dropColumn('picked_quantity');
        });
    }
};
