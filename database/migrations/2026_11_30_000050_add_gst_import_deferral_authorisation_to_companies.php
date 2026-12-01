<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('gst_deferral_approved')->default(false);
            $table->string('gst_deferral_approval_reference', 120)->nullable();
            $table->date('gst_deferral_effective_from')->nullable();
            $table->date('gst_deferral_effective_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['gst_deferral_approved', 'gst_deferral_approval_reference', 'gst_deferral_effective_from', 'gst_deferral_effective_to']);
        });
    }
};
