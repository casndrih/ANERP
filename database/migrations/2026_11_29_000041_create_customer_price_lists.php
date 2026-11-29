<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('customer_price_lists', function(Blueprint $t) {
   $t->id(); $t->foreignId('company_id')->constrained()->cascadeOnDelete();
   $t->string('code',40); $t->string('name',160); $t->string('currency',3)->default('PGK');
   $t->date('starts_on')->nullable(); $t->date('ends_on')->nullable(); $t->boolean('is_active')->default(true);
   $t->timestamps(); $t->unique(['company_id','code']); $t->index(['company_id','is_active']);
  });
  Schema::create('customer_price_list_items', function(Blueprint $t) {
   $t->id(); $t->foreignId('company_id')->constrained()->cascadeOnDelete();
   $t->foreignId('price_list_id')->constrained('customer_price_lists')->cascadeOnDelete();
   $t->foreignId('product_id')->constrained()->cascadeOnDelete(); $t->decimal('unit_price',14,2);
   $t->timestamps(); $t->unique(['price_list_id','product_id']); $t->index(['company_id','product_id']);
  });
  Schema::table('customers', function(Blueprint $t) {
   $t->foreignId('price_list_id')->nullable()->constrained('customer_price_lists')->nullOnDelete();
   $t->decimal('max_discount_percent',5,2)->default(0);
  });
  Schema::table('sales_order_lines', function(Blueprint $t) {
   $t->decimal('list_price',14,2)->default(0); $t->decimal('discount_percent',5,2)->default(0);
  });
 }
 public function down(): void {
  Schema::table('sales_order_lines',fn(Blueprint $t)=>$t->dropColumn(['list_price','discount_percent']));
  Schema::table('customers',fn(Blueprint $t)=>$t->dropConstrainedForeignId('price_list_id'));
  Schema::table('customers',fn(Blueprint $t)=>$t->dropColumn('max_discount_percent'));
  Schema::dropIfExists('customer_price_list_items'); Schema::dropIfExists('customer_price_lists');
 }
};
