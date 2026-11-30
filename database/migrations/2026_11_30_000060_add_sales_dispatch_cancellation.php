<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales_dispatches', function (Blueprint $table) {
            $table->foreignId('cancelled_by')->nullable()->after('pod_recorded_by')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('delivered_at');
            $table->string('cancellation_reason', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_dispatches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancellation_reason']);
        });
    }
};
