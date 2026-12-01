<?php
namespace App\Http\Controllers;
use App\Models\Customer;
use App\Models\Product;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
class CustomerPriceListController extends Controller {
 public function index(Request $request) {
  CompanyAuthorizer::requirePermission($request,'sales.view'); $id=CompanyAuthorizer::activeCompanyId($request);
  return view('sales.price-lists.index',[
   'lists'=>DB::table('customer_price_lists')->where('company_id',$id)->orderBy('name')->get(),
   'customers'=>Customer::where('company_id',$id)->where('is_active',true)->orderBy('name')->get(),
   'products'=>Product::where('company_id',$id)->where('is_active',true)->orderBy('sku')->get(),
   'items'=>DB::table('customer_price_list_items as i')->join('customer_price_lists as l','l.id','=','i.price_list_id')->join('products as p','p.id','=','i.product_id')->where('i.company_id',$id)->select('i.*','l.name as list_name','p.sku','p.name as product_name')->orderBy('l.name')->get()
  ]);
 }
 public function store(Request $request) {
  CompanyAuthorizer::requirePermission($request,'sales.pricing.manage'); $id=CompanyAuthorizer::activeCompanyId($request);
  $d=$request->validate(['code'=>['required','string','max:40',Rule::unique('customer_price_lists')->where(fn($q)=>$q->where('company_id',$id))],'name'=>['required','string','max:160'],'starts_on'=>['nullable','date'],'ends_on'=>['nullable','date','after_or_equal:starts_on']]);
  DB::table('customer_price_lists')->insert($d+['company_id'=>$id,'currency'=>'PGK','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
  return back()->with('status','Customer price list created.');
 }
 public function setItem(Request $request) {
  CompanyAuthorizer::requirePermission($request,'sales.pricing.manage'); $id=CompanyAuthorizer::activeCompanyId($request);
  $d=$request->validate(['price_list_id'=>['required','integer',Rule::exists('customer_price_lists','id')->where(fn($q)=>$q->where('company_id',$id)->where('is_active',true))],'product_id'=>['required','integer',Rule::exists('products','id')->where(fn($q)=>$q->where('company_id',$id)->where('is_active',true))],'unit_price'=>['required','numeric','min:0','max:999999999']]);
  DB::table('customer_price_list_items')->updateOrInsert(['company_id'=>$id,'price_list_id'=>$d['price_list_id'],'product_id'=>$d['product_id']],['unit_price'=>round((float)$d['unit_price'],2),'created_at'=>now(),'updated_at'=>now()]);
  return back()->with('status','Product price saved.');
 }
 public function assign(Request $request,int $customer) {
  CompanyAuthorizer::requirePermission($request,'sales.pricing.manage'); $id=CompanyAuthorizer::activeCompanyId($request);
  $d=$request->validate(['price_list_id'=>['nullable','integer',Rule::exists('customer_price_lists','id')->where(fn($q)=>$q->where('company_id',$id)->where('is_active',true))],'max_discount_percent'=>['required','numeric','min:0','max:100']]);
  Customer::where('company_id',$id)->lockForUpdate()->findOrFail($customer)->update(['price_list_id'=>$d['price_list_id']??null,'max_discount_percent'=>$d['max_discount_percent']]);
  return back()->with('status','Customer price list and discount ceiling assigned.');
 }
}
