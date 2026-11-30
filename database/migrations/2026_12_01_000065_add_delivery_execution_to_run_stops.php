<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales_delivery_run_stops', function (Blueprint $table) {
            $table->string('status', 20)->default('pending')->after('stop_sequence');
            $table->timestamp('arrived_at')->nullable()->after('status');
            $table->timestamp('departed_at')->nullable()->after('arrived_at');
            $table->string('delivery_outcome', 20)->nullable()->after('departed_at');
            $table->text('failure_reason')->nullable()->after('delivery_outcome');
            $table->foreignId('resolved_by')->nullable()->after('failure_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable()->after('resolved_by');
            $table->index(['sales_delivery_run_id', 'status'], 'sales_delivery_stop_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sales_delivery_run_stops', function (Blueprint $table) {
            $table->dropIndex('sales_delivery_stop_status_idx');
            $table->dropConstrainedForeignId('resolved_by');
            $table->dropColumn(['status', 'arrived_at', 'departed_at', 'delivery_outcome', 'failure_reason', 'resolved_at']);
        });
    }
};
