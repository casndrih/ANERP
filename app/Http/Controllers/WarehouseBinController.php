<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Support\CompanyAuthorizer;
use App\Support\InventoryLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WarehouseBinController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $warehouses = Warehouse::where('company_id', $companyId)->where('is_active', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get();
        $bins = WarehouseBin::where('company_id', $companyId)
            ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
            ->with('warehouse')->orderBy('warehouse_id')->orderBy('code')->get();
        $products = Product::where('company_id', $companyId)->where('is_active', true)->where('track_stock', true)->orderBy('name')->get();
        $balances = DB::table('stock_bin_movements')
            ->where('company_id', $companyId)
            ->selectRaw("warehouse_bin_id, product_id, SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('pick','transfer_out','dispatch_complete') THEN -quantity ELSE 0 END) AS on_hand")
            ->groupBy('warehouse_bin_id', 'product_id')->havingRaw("SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('pick','transfer_out','dispatch_complete') THEN -quantity ELSE 0 END) > 0")
            ->get();
        $balanceProducts = Product::whereIn('id', $balances->pluck('product_id')->unique())->get()->keyBy('id');
        return view('inventory.bins.index', compact('warehouses', 'bins', 'products', 'balances', 'balanceProducts'));
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->when($branchId, fn ($w) => $w->where('branch_id', $branchId)) )],
            'code' => ['required', 'string', 'max:60'],
            'barcode' => ['required', 'string', 'max:120', Rule::unique('warehouse_bins')->where(fn ($q) => $q->where('company_id', $companyId))],
            'name' => ['nullable', 'string', 'max:160'],
            'zone' => ['nullable', 'string', 'max:40'], 'aisle' => ['nullable', 'string', 'max:40'],
            'rack' => ['nullable', 'string', 'max:40'], 'shelf' => ['nullable', 'string', 'max:40'],
            'bin_type' => ['required', Rule::in(['pick', 'reserve', 'quarantine'])],
        ]);
        $exists = WarehouseBin::where('warehouse_id', $data['warehouse_id'])->where('code', $data['code'])->exists();
        if ($exists) throw ValidationException::withMessages(['code' => 'That bin code already exists in this warehouse.']);
        $data['company_id'] = $companyId;
        WarehouseBin::create($data);
        return back()->with('status', 'Warehouse bin created. Print and attach its unique barcode before use.');
    }

    public function putaway(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'warehouse_bin_id' => ['required', 'integer', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ]);
        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $bin = WarehouseBin::where('company_id', $companyId)
                ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
                ->lockForUpdate()->findOrFail($data['warehouse_bin_id']);
            $product = Product::where('company_id', $companyId)->lockForUpdate()->findOrFail($data['product_id']);
            if (!$product->track_stock) throw ValidationException::withMessages(['product_id' => 'Stock tracking is disabled for this product.']);
            if ($bin->bin_type === 'quarantine') throw ValidationException::withMessages(['warehouse_bin_id' => 'Quarantine bins cannot receive sellable put-away stock.']);
            $warehouseOnHand = InventoryLedger::onHand($companyId, (int) $bin->warehouse_id, (int) $product->id);
            $allocated = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)
                ->where('warehouse_id', $bin->warehouse_id)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('transfer_out','dispatch_complete') THEN -quantity ELSE 0 END),0) AS balance")
                ->value('balance');
            $available = $warehouseOnHand - $allocated;
            if ((float) $data['quantity'] > $available + 0.0005) {
                throw ValidationException::withMessages(['quantity' => 'Put-away exceeds unallocated warehouse stock. Available to put away: '.max(0, $available).'.']);
            }
            DB::table('stock_bin_movements')->insert([
                'company_id' => $companyId, 'warehouse_id' => $bin->warehouse_id,
                'warehouse_bin_id' => $bin->id, 'product_id' => $product->id,
                'movement_type' => 'putaway', 'quantity' => round((float) $data['quantity'], 3),
                'reference_type' => 'putaway', 'created_by' => $request->user()->id,
                'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'Stock put away into the selected bin. Warehouse ledger quantity was not changed.');
    }

    public function transfer(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'source_bin_id' => ['required', 'integer', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'destination_bin_id' => ['required', 'integer', 'different:source_bin_id', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ]);

        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $bins = WarehouseBin::where('company_id', $companyId)
                ->whereIn('id', [$data['source_bin_id'], $data['destination_bin_id']])
                ->where('is_active', true)
                ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
                ->lockForUpdate()->get()->keyBy('id');
            if ($bins->count() !== 2) {
                throw ValidationException::withMessages(['destination_bin_id' => 'Both bins must belong to an accessible warehouse in the active company.']);
            }
            $source = $bins->get((int) $data['source_bin_id']);
            $destination = $bins->get((int) $data['destination_bin_id']);
            if ((int) $source->warehouse_id !== (int) $destination->warehouse_id) {
                throw ValidationException::withMessages(['destination_bin_id' => 'Inter-bin transfers must remain within the same warehouse. Use a stock transfer for movement between warehouses.']);
            }
            if ($source->bin_type === 'quarantine' || $destination->bin_type === 'quarantine') {
                throw ValidationException::withMessages(['destination_bin_id' => 'Quarantine stock must use the controlled quarantine workflow, not a normal bin transfer.']);
            }
            $product = Product::where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($data['product_id']);
            if (!$product->track_stock) {
                throw ValidationException::withMessages(['product_id' => 'Stock tracking is disabled for this product.']);
            }
            $balance = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)
                ->where('warehouse_id', $source->warehouse_id)->where('warehouse_bin_id', $source->id)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('pick','transfer_out') THEN -quantity ELSE 0 END),0) AS balance")
                ->value('balance');
            if ((float) $data['quantity'] > $balance + 0.0005) {
                throw ValidationException::withMessages(['quantity' => 'Transfer exceeds the source bin balance. Available: '.$balance.'.']);
            }
            $quantity = round((float) $data['quantity'], 3);
            $now = now();
            foreach ([[$source, 'transfer_out'], [$destination, 'transfer_in']] as [$bin, $type]) {
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $source->warehouse_id,
                    'warehouse_bin_id' => $bin->id, 'product_id' => $product->id,
                    'movement_type' => $type, 'quantity' => $quantity,
                    'reference_type' => 'bin_transfer', 'reference_id' => null,
                    'created_by' => $request->user()->id, 'occurred_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });

        return back()->with('status', 'Bin transfer recorded. Warehouse stock and valuation were unchanged.');
    }
}
