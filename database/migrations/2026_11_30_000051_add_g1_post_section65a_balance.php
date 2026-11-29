<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('gst_returns', function (Blueprint $table) {
            $table->decimal('net_after_section65a_credit', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('gst_returns', function (Blueprint $table) {
            $table->dropColumn('net_after_section65a_credit');
        });
    }
};
