<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_dispatch_pod_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_dispatch_id')->constrained()->cascadeOnDelete();
            $table->string('evidence_type', 20);
            $table->string('original_filename', 255);
            $table->string('storage_path', 500);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('uploaded_at');
            $table->timestamps();
            $table->index(['company_id', 'sales_dispatch_id', 'evidence_type'], 'sales_dispatch_pod_scope_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_dispatch_pod_attachments');
    }
};
