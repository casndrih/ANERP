<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('gst_returns', function (Blueprint $table) {
            $table->decimal('deferred_import_liability', 14, 2)->default(0);
            $table->decimal('exempt_input_adjustment', 14, 2)->default(0);
            $table->decimal('private_use_input_adjustment', 14, 2)->default(0);
            $table->string('adjustment_evidence_reference', 120)->nullable();
            $table->longText('province_schedule')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gst_returns', function (Blueprint $table) {
            $table->dropColumn([
                'deferred_import_liability', 'exempt_input_adjustment',
                'private_use_input_adjustment', 'adjustment_evidence_reference', 'province_schedule',
            ]);
        });
    }
};
