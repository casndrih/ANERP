<?php
namespace App\Http\Controllers;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use App\Support\CompanyAuthorizer;
use App\Support\InventoryLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockMovementController extends Controller {
    public function index(Request $request) {
        CompanyAuthorizer::requirePermission($request,'inventory.view');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        $warehouses=Warehouse::where('company_id',$companyId)->where('is_active',true)->when($branchId,fn($q)=>$q->where('branch_id',$branchId))->orderBy('name')->get();
        $products=Product::where('company_id',$companyId)->where('is_active',true)->where('track_stock',true)->orderBy('name')->get();
        $valuationMethod=DB::table('inventory_valuation_settings')->where('company_id',$companyId)->value('valuation_method') ?? 'weighted_average';
        $membership=$request->user()->companies()->where('companies.id',$companyId)->wherePivot('is_active',true)->first();
        $canManageValuation=$branchId===null && in_array($membership?->pivot?->role_code,['owner','admin'],true);
        $movements=StockMovement::where('company_id',$companyId)->when($branchId,fn($q)=>$q->whereHas('warehouse',fn($w)=>$w->where('branch_id',$branchId)))->with(['product','warehouse'])->latest('occurred_at')->paginate(30);
        $transfers=StockTransfer::where('company_id',$companyId)->when($branchId,fn($q)=>$q->whereHas('fromWarehouse',fn($w)=>$w->where('branch_id',$branchId))->whereHas('toWarehouse',fn($w)=>$w->where('branch_id',$branchId)))->with(['fromWarehouse','toWarehouse','product'])->latest()->limit(50)->get();
        $balances=StockMovement::where('stock_movements.company_id',$companyId)
            ->join('products','products.id','=','stock_movements.product_id')
            ->join('warehouses','warehouses.id','=','stock_movements.warehouse_id')
            ->when($branchId,fn($q)=>$q->where('warehouses.branch_id',$branchId))
            ->selectRaw("stock_movements.product_id, stock_movements.warehouse_id, products.name as product_name, products.sku, warehouses.name as warehouse_name, SUM(CASE WHEN movement_type IN ('opening','purchase_receipt','transfer_in','adjustment_in') THEN quantity WHEN movement_type IN ('issue','transfer_out','adjustment_out') THEN -quantity ELSE 0 END) as on_hand")
            ->groupBy('stock_movements.product_id','stock_movements.warehouse_id','products.name','products.sku','warehouses.name')
            ->orderBy('products.name')->get();
        return view('inventory.movements.index',compact('warehouses','products','movements','transfers','balances','valuationMethod','canManageValuation'));
    }

    public function updateValuationMethod(Request $request) {
        CompanyAuthorizer::requireCompanyWideAccess($request);
        CompanyAuthorizer::requireRole($request,['owner','admin']);
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $data=$request->validate(['valuation_method'=>['required',Rule::in(['fifo','weighted_average'])]]);
        DB::transaction(function() use($companyId,$data,$request) {
            $current=DB::table('inventory_valuation_settings')->where('company_id',$companyId)->value('valuation_method');
            DB::table('inventory_valuation_settings')->updateOrInsert(
                ['company_id'=>$companyId],
                ['valuation_method'=>$data['valuation_method'],'updated_by'=>$request->user()->id,'updated_at'=>now(),'created_at'=>now()]
            );
            $effectiveCurrent=$current ?? 'weighted_average';
            if($effectiveCurrent!==$data['valuation_method']) {
                DB::table('inventory_cost_layers')->where('company_id',$companyId)->delete();
                DB::table('inventory_cost_balances')->where('company_id',$companyId)->update(['is_initialized'=>false,'updated_at'=>now()]);
            }
        });
        return back()->with('status','Inventory valuation method updated. Existing posted movements and journals have not been rewritten.');
    }

    public function store(Request $request) {
        CompanyAuthorizer::requirePermission($request,'inventory.manage');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        $data=$request->validate([
            'movement_type'=>['required',Rule::in(['opening','issue','adjustment_in','adjustment_out'])],
            'warehouse_id'=>['required','integer',Rule::exists('warehouses','id')->where(fn($q)=>$q->where('company_id',$companyId)->where('is_active',true)->when($branchId,fn($w)=>$w->where('branch_id',$branchId)))],
            'product_id'=>['required','integer',Rule::exists('products','id')->where(fn($q)=>$q->where('company_id',$companyId)->where('is_active',true))],
            'quantity'=>['required','numeric','gt:0'],
            'unit_cost'=>['required','numeric','min:0'],
            'notes'=>['nullable','string','max:500'],
        ]);
        DB::transaction(function() use($data,$companyId,$request) {
            $product=Product::where('company_id',$companyId)->whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
            if(!$product->track_stock) throw ValidationException::withMessages(['product_id'=>'Stock tracking is disabled for this product.']);
            if(in_array($data['movement_type'],['issue','adjustment_out'],true)) {
                $onHand=InventoryLedger::onHand($companyId,(int)$data['warehouse_id'],(int)$product->id);
                if((float)$data['quantity']>$onHand) throw ValidationException::withMessages(['quantity'=>"Insufficient stock. Available: {$onHand}."]);
            }
            InventoryLedger::record($companyId,(int)$data['warehouse_id'],(int)$product->id,$data['movement_type'],(float)$data['quantity'],(float)$data['unit_cost'],$request->user()->id,'manual',null,$data['notes']??null);
        });
        return back()->with('status','Stock movement recorded in the inventory ledger.');
    }

    public function transfer(Request $request) {
        CompanyAuthorizer::requirePermission($request,'inventory.transfer');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        $data=$request->validate([
            'from_warehouse_id'=>['required','integer',Rule::exists('warehouses','id')->where(fn($q)=>$q->where('company_id',$companyId)->where('is_active',true)->when($branchId,fn($w)=>$w->where('branch_id',$branchId)))],
            'to_warehouse_id'=>['required','different:from_warehouse_id','integer',Rule::exists('warehouses','id')->where(fn($q)=>$q->where('company_id',$companyId)->where('is_active',true)->when($branchId,fn($w)=>$w->where('branch_id',$branchId)))],
            'product_id'=>['required','integer',Rule::exists('products','id')->where(fn($q)=>$q->where('company_id',$companyId)->where('is_active',true))],
            'quantity'=>['required','numeric','gt:0'],
            'unit_cost'=>['required','numeric','min:0'],
            'notes'=>['nullable','string','max:500'],
        ]);
        $transfer = StockTransfer::create([
            'company_id'=>$companyId,
            'transfer_number'=>'TRF-'.now()->format('ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
            'from_warehouse_id'=>$data['from_warehouse_id'],
            'to_warehouse_id'=>$data['to_warehouse_id'],
            'product_id'=>$data['product_id'],
            'quantity'=>$data['quantity'],
            'unit_cost'=>$data['unit_cost'],
            'status'=>'pending_dispatch',
            'notes'=>$data['notes']??null,
            'created_by'=>$request->user()->id,
        ]);
        return back()->with('status',"Transfer {$transfer->transfer_number} created. Dispatch requires a separate operator.");
    }

    public function dispatchTransfer(Request $request, StockTransfer $transfer) {
        CompanyAuthorizer::requirePermission($request,'inventory.transfer');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        abort_unless((int)$transfer->company_id===$companyId,404);
        abort_unless(!$branchId || ($transfer->fromWarehouse()->where('branch_id',$branchId)->exists() && $transfer->toWarehouse()->where('branch_id',$branchId)->exists()),404);
        DB::transaction(function() use($request,$transfer,$companyId) {
            $locked=StockTransfer::where('company_id',$companyId)->lockForUpdate()->findOrFail($transfer->id);
            if($locked->status!=='pending_dispatch') throw ValidationException::withMessages(['transfer'=>'Only pending transfers can be dispatched.']);
            if((int)$locked->created_by===(int)$request->user()->id) throw ValidationException::withMessages(['transfer'=>'The transfer creator cannot dispatch their own transfer.']);
            $product=Product::where('company_id',$companyId)->whereKey($locked->product_id)->lockForUpdate()->firstOrFail();
            if(!$product->track_stock) throw ValidationException::withMessages(['transfer'=>'Stock tracking is disabled for this product.']);
            $available=InventoryLedger::onHand($companyId,(int)$locked->from_warehouse_id,(int)$product->id);
            if((float)$locked->quantity>$available) throw ValidationException::withMessages(['transfer'=>"Insufficient source stock. Available: {$available}."]);
            InventoryLedger::record($companyId,(int)$locked->from_warehouse_id,(int)$product->id,'transfer_out',(float)$locked->quantity,(float)$locked->unit_cost,$request->user()->id,'stock_transfer',$locked->id,$locked->notes);
            $locked->forceFill(['status'=>'in_transit','dispatched_at'=>now(),'dispatched_by'=>$request->user()->id])->save();
        });
        return back()->with('status','Transfer dispatched. Quantity is now in transit pending destination confirmation.');
    }

    public function receiveTransfer(Request $request, StockTransfer $transfer) {
        CompanyAuthorizer::requirePermission($request,'inventory.transfer');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        abort_unless((int)$transfer->company_id===$companyId,404);
        abort_unless(!$branchId || ($transfer->fromWarehouse()->where('branch_id',$branchId)->exists() && $transfer->toWarehouse()->where('branch_id',$branchId)->exists()),404);
        $data=$request->validate([
            'received_quantity'=>['required','numeric','min:0'],
            'discrepancy_notes'=>['nullable','string','max:1000'],
        ]);
        DB::transaction(function() use($request,$transfer,$companyId,$data) {
            $locked=StockTransfer::where('company_id',$companyId)->lockForUpdate()->findOrFail($transfer->id);
            if($locked->status!=='in_transit') throw ValidationException::withMessages(['transfer'=>'Only in-transit transfers can be received.']);
            if((int)$locked->created_by===(int)$request->user()->id || (int)$locked->dispatched_by===(int)$request->user()->id) throw ValidationException::withMessages(['transfer'=>'The creator and dispatch operator cannot confirm receipt.']);
            if((float)$data['received_quantity']>(float)$locked->quantity) throw ValidationException::withMessages(['received_quantity'=>'Received quantity cannot exceed dispatched quantity.']);
            $received=(float)$data['received_quantity'];
            $expected=(float)$locked->quantity;
            $hasDiscrepancy=abs($expected-$received)>0.0005;
            if($hasDiscrepancy && trim((string)($data['discrepancy_notes']??''))==='') throw ValidationException::withMessages(['discrepancy_notes'=>'Explain any shortage or discrepancy before confirming receipt.']);
            if($received>0) InventoryLedger::record($companyId,(int)$locked->to_warehouse_id,(int)$locked->product_id,'transfer_in',$received,(float)$locked->unit_cost,$request->user()->id,'stock_transfer',$locked->id,$data['discrepancy_notes']??$locked->notes);
            $locked->forceFill([
                'received_quantity'=>$received,
                'status'=>$hasDiscrepancy?'received_with_discrepancy':'received',
                'received_at'=>now(),
                'received_by'=>$request->user()->id,
                'discrepancy_notes'=>$hasDiscrepancy?$data['discrepancy_notes']:null,
            ])->save();
        });
        return back()->with('status','Transfer receipt confirmed and destination stock posted.');
    }
}
