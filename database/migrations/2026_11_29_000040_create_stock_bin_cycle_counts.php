<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('stock_bin_cycle_counts', function (Blueprint $table) {
   $table->id(); $table->foreignId('company_id')->constrained()->cascadeOnDelete();
   $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
   $table->foreignId('warehouse_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
   $table->foreignId('product_id')->constrained()->restrictOnDelete();
   $table->string('count_number',40); $table->decimal('expected_quantity',14,3);
   $table->decimal('counted_quantity',14,3); $table->decimal('variance',14,3);
   $table->string('reason',1000); $table->string('status',20)->default('pending');
   $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
   $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
   $table->string('approval_notes',1000)->nullable(); $table->timestamp('counted_at');
   $table->timestamp('approved_at')->nullable(); $table->timestamps();
   $table->unique(['company_id','count_number']); $table->index(['company_id','warehouse_id','status']);
  });
 }
 public function down(): void { Schema::dropIfExists('stock_bin_cycle_counts'); }
};
