<?php
namespace App\Http\Controllers;
use App\Models\Product;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class ProductController extends Controller {
 public function index(Request $request) {
  CompanyAuthorizer::requirePermission($request,'inventory.view'); $companyId=CompanyAuthorizer::activeCompanyId($request);
  $products=Product::with('barcodeAliases')->where('company_id',$companyId)->orderBy('name')->paginate(25);
  return view('inventory.products.index',['products'=>$products,'company'=>$request->attributes->get('activeCompany')]);
 }
 public function store(Request $request) {
  CompanyAuthorizer::requirePermission($request,'inventory.manage'); $companyId=CompanyAuthorizer::activeCompanyId($request);
  $data=$request->validate([
   'sku'=>['required','string','max:80',Rule::unique('products')->where(fn($q)=>$q->where('company_id',$companyId))],
   'name'=>['required','string','max:255'],'barcode'=>['nullable','string','max:120'],
   'barcode_aliases'=>['nullable','string','max:4000'],'unit'=>['required','string','max:30'],
   'standard_cost'=>['required','numeric','min:0'],'selling_price'=>['required','numeric','min:0'],
   'weight_kg'=>['nullable','numeric','gt:0'],'volume_m3'=>['nullable','numeric','gt:0'],'track_stock'=>['sometimes','boolean'],
  ]);
  $primary=trim((string)($data['barcode']??''));
  $aliases=preg_split('/[\r\n,;]+/',(string)($data['barcode_aliases']??''),-1,PREG_SPLIT_NO_EMPTY);
  $codes=array_values(array_filter(array_map('trim',array_merge($primary!==''?[$primary]:[],$aliases))));
  if(count($codes)>21) throw ValidationException::withMessages(['barcode_aliases'=>'A product can have one primary barcode and up to 20 additional aliases.']);
  if(count($codes)!==count(array_unique($codes))) throw ValidationException::withMessages(['barcode_aliases'=>'The same barcode was entered more than once for this product.']);
  foreach($codes as $code) {
   if(strlen($code)>120) throw ValidationException::withMessages(['barcode_aliases'=>'Each barcode must be 120 characters or fewer.']);
   if(ctype_digit($code) && in_array(strlen($code),[8,12,13,14],true) && !self::validGtin($code)) throw ValidationException::withMessages(['barcode_aliases'=>"GTIN {$code} has an invalid check digit."]);
   if(DB::table('product_barcodes')->where('company_id',$companyId)->where('barcode',$code)->exists()) throw ValidationException::withMessages(['barcode_aliases'=>"Barcode {$code} is already assigned in this company."]);
  }
  unset($data['barcode_aliases']); $data['barcode']=$primary!==''?$primary:null; $data['company_id']=$companyId; $data['track_stock']=$request->boolean('track_stock');
  DB::transaction(function() use($data,$codes,$primary,$companyId) {
   $product=Product::create($data);
   foreach($codes as $code) DB::table('product_barcodes')->insert([
    'company_id'=>$companyId,'product_id'=>$product->id,'barcode'=>$code,
    'barcode_type'=>$code===$primary?'primary':(ctype_digit($code) && in_array(strlen($code),[8,12,13,14],true)?'gtin':'alias'),
    'created_at'=>now(),'updated_at'=>now(),
   ]);
  });
  return redirect()->route('inventory.products.index')->with('status','Product created with '.count($codes).' barcode identifier(s).');
 }
 private static function validGtin(string $value): bool {
  if(!preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/',$value)) return false;
  $digits=array_map('intval',str_split($value)); $check=array_pop($digits); $sum=0;
  foreach(array_reverse($digits) as $index=>$digit) $sum += $digit * ($index%2===0?3:1);
  return ((10-($sum%10))%10)===$check;
 }
}
