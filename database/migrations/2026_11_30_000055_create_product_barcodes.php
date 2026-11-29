<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
 public function up(): void {
  Schema::create('product_barcodes', function (Blueprint $table) {
   $table->id(); $table->foreignId('company_id')->constrained()->cascadeOnDelete();
   $table->foreignId('product_id')->constrained()->cascadeOnDelete();
   $table->string('barcode',120); $table->string('barcode_type',20)->default('alias'); $table->timestamps();
   $table->unique(['company_id','barcode'],'product_barcodes_company_barcode_unique');
   $table->index(['product_id','barcode_type'],'product_barcodes_product_type_idx');
  });
  DB::table('products')->whereNotNull('barcode')->where('barcode','<>','')->orderBy('id')
   ->get(['id','company_id','barcode'])->each(function($product) {
    DB::table('product_barcodes')->insertOrIgnore([
     'company_id'=>$product->company_id,'product_id'=>$product->id,'barcode'=>$product->barcode,
     'barcode_type'=>'primary','created_at'=>now(),'updated_at'=>now(),
    ]);
   });
 }
 public function down(): void { Schema::dropIfExists('product_barcodes'); }
};
