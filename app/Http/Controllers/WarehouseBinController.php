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

    private function reservedBinQuantity(int $companyId, int $binId, int $productId): float
    {
        return (float) DB::table('sales_order_bin_allocations as a')
            ->join('sales_orders as so', 'so.id', '=', 'a.sales_order_id')
            ->where('a.company_id', $companyId)->where('a.warehouse_bin_id', $binId)
            ->where('a.product_id', $productId)->where('a.status', 'reserved')
            ->whereIn('so.status', ['approved', 'fulfilled'])
            ->selectRaw('COALESCE(SUM(CASE WHEN a.reserved_quantity > a.picked_quantity THEN a.reserved_quantity - a.picked_quantity ELSE 0 END), 0) AS reserved_quantity')
            ->value('reserved_quantity');
    }

    private function filteredBinBalances(Request $request, int $companyId, ?int $branchId)
    {
        $filters = $request->validate([
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'bin_type' => ['nullable', Rule::in(['pick', 'reserve', 'quarantine'])],
        ]);

        $in = "movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return')";
        $out = "movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out')";

        return DB::table('stock_bin_movements as m')
            ->join('warehouse_bins as b', 'b.id', '=', 'm.warehouse_bin_id')
            ->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('w.branch_id', $branchId))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('m.warehouse_id', $id))
            ->when($filters['product_id'] ?? null, fn ($q, $id) => $q->where('m.product_id', $id))
            ->when($filters['bin_type'] ?? null, fn ($q, $type) => $q->where('b.bin_type', $type))
            ->select('m.warehouse_bin_id', 'm.product_id', 'w.code as warehouse_code', 'b.code as bin_code', 'b.barcode', 'b.bin_type', 'p.sku', 'p.name as product_name')
            ->selectRaw("SUM(CASE WHEN {$in} THEN m.quantity WHEN {$out} THEN -m.quantity ELSE 0 END) AS on_hand")
            ->groupBy('m.warehouse_bin_id', 'm.product_id', 'w.code', 'b.code', 'b.barcode', 'b.bin_type', 'p.sku', 'p.name')
            ->havingRaw("SUM(CASE WHEN {$in} THEN m.quantity WHEN {$out} THEN -m.quantity ELSE 0 END) > 0")
            ->orderBy('w.code')->orderBy('b.code')->orderBy('p.sku')->get();
    }

    public function exportBalances(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $balances = $this->filteredBinBalances($request, $companyId, $branchId);
        $replenishmentRules = DB::table('bin_replenishment_rules as r')
            ->join('warehouses as w', 'w.id', '=', 'r.warehouse_id')
            ->join('products as p', 'p.id', '=', 'r.product_id')
            ->join('warehouse_bins as pb', 'pb.id', '=', 'r.pick_bin_id')
            ->join('warehouse_bins as rb', 'rb.id', '=', 'r.reserve_bin_id')
            ->where('r.company_id', $companyId)->where('r.is_active', true)
            ->when($branchId, fn ($q) => $q->where('w.branch_id', $branchId))
            ->select('r.*', 'w.code as warehouse_code', 'p.sku', 'p.name as product_name', 'pb.code as pick_bin_code', 'rb.code as reserve_bin_code')
            ->orderBy('w.code')->orderBy('pb.code')->get();

        return response()->streamDownload(function () use ($balances) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Warehouse', 'Bin', 'Barcode', 'Bin type', 'Product SKU', 'Product', 'On hand']);
            foreach ($balances as $balance) {
                fputcsv($output, [$balance->warehouse_code, $balance->bin_code, $balance->barcode, $balance->bin_type, $balance->sku, $balance->product_name, number_format((float) $balance->on_hand, 3, '.', '')]);
            }
            fclose($output);
        }, 'warehouse-bin-balances-' . now()->format('Ymd-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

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
        $balances = $this->filteredBinBalances($request, $companyId, $branchId);
        $balanceProducts = Product::whereIn('id', $balances->pluck('product_id')->unique())->get()->keyBy('id');
        $quarantineCases = DB::table('stock_quarantine_cases as qc')->join('products as p', 'p.id', '=', 'qc.product_id')
            ->join('warehouse_bins as qb', 'qb.id', '=', 'qc.quarantine_bin_id')->join('warehouses as w', 'w.id', '=', 'qc.warehouse_id')
            ->where('qc.company_id', $companyId)->where('qc.status', 'open')
            ->when($branchId, fn ($q) => $q->where('w.branch_id', $branchId))
            ->select('qc.*', 'p.sku', 'p.name as product_name', 'qb.code as quarantine_bin_code', 'w.code as warehouse_code')
            ->orderBy('qc.created_at')->get();
         $cycleCounts = DB::table('stock_bin_cycle_counts as cc')->join('warehouse_bins as b', 'b.id', '=', 'cc.warehouse_bin_id')->join('warehouses as w', 'w.id', '=', 'cc.warehouse_id')->join('products as p', 'p.id', '=', 'cc.product_id')->where('cc.company_id', $companyId)->where('cc.status', 'pending')->when($branchId, fn ($q) => $q->where('w.branch_id', $branchId))->select('cc.*', 'b.code as bin_code', 'w.code as warehouse_code', 'p.sku', 'p.name as product_name')->orderBy('cc.counted_at')->get();
        return view('inventory.bins.index', compact('warehouses', 'bins', 'products', 'balances', 'balanceProducts', 'quarantineCases', 'cycleCounts', 'replenishmentRules'));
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
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('transfer_out','dispatch_complete','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")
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
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")
                ->value('balance');
            $reserved = $this->reservedBinQuantity($companyId, (int) $source->id, (int) $product->id);
            $available = max(0, $balance - $reserved);
            if ((float) $data['quantity'] > $available + 0.0005) {
                throw ValidationException::withMessages(['quantity' => 'Transfer exceeds unreserved source-bin stock. Available: '.$available.'.']);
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

    public function quarantine(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'source_bin_id' => ['required', 'integer', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'quarantine_bin_id' => ['required', 'integer', 'different:source_bin_id', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->where('track_stock', true))],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'], 'reason' => ['required', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $bins = WarehouseBin::where('company_id', $companyId)->whereIn('id', [$data['source_bin_id'], $data['quarantine_bin_id']])
                ->where('is_active', true)->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
                ->lockForUpdate()->get()->keyBy('id');
            if ($bins->count() !== 2) throw ValidationException::withMessages(['quarantine_bin_id' => 'Both bins must be active and within your company and branch scope.']);
            $source = $bins->get((int) $data['source_bin_id']); $hold = $bins->get((int) $data['quarantine_bin_id']);
            if ((int) $source->warehouse_id !== (int) $hold->warehouse_id || $source->bin_type === 'quarantine' || $hold->bin_type !== 'quarantine') {
                throw ValidationException::withMessages(['quarantine_bin_id' => 'Choose a sellable source bin and a quarantine bin in the same warehouse.']);
            }
            $product = Product::where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($data['product_id']);
            if (!$product->track_stock) throw ValidationException::withMessages(['product_id' => 'Stock tracking is disabled for this product.']);
            $balance = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)->where('warehouse_bin_id', $source->id)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
            $quantity = round((float) $data['quantity'], 3);
            $reserved = $this->reservedBinQuantity($companyId, (int) $source->id, (int) $product->id);
            $available = max(0, $balance - $reserved);
            if ($quantity > $available + 0.0005) throw ValidationException::withMessages(['quantity' => 'Quarantine quantity exceeds unreserved source-bin stock. Available: '.$available.'.']);
            $caseId = DB::table('stock_quarantine_cases')->insertGetId([
                'company_id' => $companyId, 'warehouse_id' => $source->warehouse_id, 'product_id' => $product->id,
                'source_bin_id' => $source->id, 'quarantine_bin_id' => $hold->id,
                'case_number' => 'Q-' . now()->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                'quantity' => $quantity, 'reason' => $data['reason'], 'status' => 'open',
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $now = now();
            foreach ([[$source, 'quarantine_out'], [$hold, 'quarantine_in']] as [$bin, $type]) {
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $source->warehouse_id, 'warehouse_bin_id' => $bin->id,
                    'product_id' => $product->id, 'movement_type' => $type, 'quantity' => $quantity,
                    'reference_type' => 'quarantine_case', 'reference_id' => $caseId, 'created_by' => $request->user()->id,
                    'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
        return back()->with('status', 'Stock moved to quarantine. Warehouse on-hand and valuation were unchanged pending disposition.');
    }

    public function releaseQuarantine(Request $request, int $case) { return $this->resolveQuarantine($request, $case, 'release'); }
    public function disposeQuarantine(Request $request, int $case) { return $this->resolveQuarantine($request, $case, 'dispose'); }

    private function resolveQuarantine(Request $request, int $caseId, string $action)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.adjust.approve');
        $companyId = CompanyAuthorizer::activeCompanyId($request); $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'destination_bin_id' => [$action === 'release' ? 'required' : 'nullable', 'integer', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'resolution_notes' => ['required', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($request, $caseId, $action, $companyId, $branchId, $data) {
            $case = DB::table('stock_quarantine_cases')->where('company_id', $companyId)->where('id', $caseId)->lockForUpdate()->first();
            abort_unless($case, 404); abort_unless($case->status === 'open', 409, 'This quarantine case has already been resolved.');
            abort_if((int) $case->created_by === (int) $request->user()->id, 403, 'The quarantine case creator cannot approve its own release or disposal.');
            $warehouse = Warehouse::where('company_id', $companyId)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->findOrFail($case->warehouse_id);
            $hold = WarehouseBin::where('company_id', $companyId)->where('warehouse_id', $warehouse->id)->where('bin_type', 'quarantine')->where('is_active', true)->lockForUpdate()->findOrFail($case->quarantine_bin_id);
            $product = Product::where('company_id', $companyId)->lockForUpdate()->findOrFail($case->product_id); $quantity = (float) $case->quantity;
            $balance = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)->where('warehouse_bin_id', $hold->id)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
            if ($quantity > $balance + 0.0005) throw ValidationException::withMessages(['case' => 'The quarantine bin no longer contains the full case quantity. Reconcile the bin before disposition.']);
            $now = now();
            if ($action === 'release') {
                $destination = WarehouseBin::where('company_id', $companyId)->where('warehouse_id', $warehouse->id)->where('is_active', true)
                    ->where('bin_type', '!=', 'quarantine')->lockForUpdate()->findOrFail($data['destination_bin_id']);
                foreach ([[$hold, 'quarantine_release_out'], [$destination, 'quarantine_release_in']] as [$bin, $type]) {
                    DB::table('stock_bin_movements')->insert([
                        'company_id' => $companyId, 'warehouse_id' => $warehouse->id, 'warehouse_bin_id' => $bin->id,
                        'product_id' => $product->id, 'movement_type' => $type, 'quantity' => $quantity,
                        'reference_type' => 'quarantine_case', 'reference_id' => $caseId, 'created_by' => $request->user()->id,
                        'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $status = 'released';
            } else {
                $warehouseOnHand = InventoryLedger::onHand($companyId, (int) $warehouse->id, (int) $product->id);
                if ($quantity > $warehouseOnHand + 0.0005) throw ValidationException::withMessages(['case' => 'Warehouse on-hand is below the quarantined quantity; disposal is blocked.']);
                $unitCost = (float) (DB::table('inventory_cost_balances')->where('company_id', $companyId)->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('average_unit_cost') ?? $product->standard_cost);
                InventoryLedger::record($companyId, (int) $warehouse->id, (int) $product->id, 'adjustment_out', $quantity, $unitCost, (int) $request->user()->id, 'quarantine_disposal', $caseId, $data['resolution_notes']);
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $warehouse->id, 'warehouse_bin_id' => $hold->id,
                    'product_id' => $product->id, 'movement_type' => 'quarantine_dispose', 'quantity' => $quantity,
                    'reference_type' => 'quarantine_case', 'reference_id' => $caseId, 'created_by' => $request->user()->id,
                    'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $status = 'disposed';
            }
            DB::table('stock_quarantine_cases')->where('id', $caseId)->update([
                'status' => $status, 'resolved_by' => $request->user()->id, 'resolution_notes' => $data['resolution_notes'],
                'resolved_at' => $now, 'updated_at' => $now,
            ]);
        });
        return back()->with('status', $action === 'release' ? 'Quarantine stock released to a sellable bin after independent approval.' : 'Quarantine stock disposed and the inventory adjustment was posted.');
    }


    public function storeCycleCount(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request); $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'warehouse_bin_id' => ['required', 'integer', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->where('track_stock', true))],
            'counted_quantity' => ['required', 'numeric', 'min:0', 'max:1000000'], 'reason' => ['required', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $bin = WarehouseBin::where('company_id', $companyId)->where('is_active', true)
                ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
                ->lockForUpdate()->findOrFail($data['warehouse_bin_id']);
            if ($bin->bin_type === 'quarantine') throw ValidationException::withMessages(['warehouse_bin_id' => 'Quarantine bins are reconciled through their controlled case workflow.']);
            $product = Product::where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($data['product_id']);
            if (!$product->track_stock) throw ValidationException::withMessages(['product_id' => 'Stock tracking is disabled for this product.']);
            $expected = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)->where('warehouse_id', $bin->warehouse_id)->where('warehouse_bin_id', $bin->id)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
            DB::table('stock_bin_cycle_counts')->insert([
                'company_id' => $companyId, 'warehouse_id' => $bin->warehouse_id, 'warehouse_bin_id' => $bin->id, 'product_id' => $product->id,
                'count_number' => 'CC-' . now()->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                'expected_quantity' => round($expected, 3), 'counted_quantity' => round((float) $data['counted_quantity'], 3),
                'variance' => round((float) $data['counted_quantity'] - $expected, 3), 'reason' => $data['reason'],
                'status' => 'pending', 'created_by' => $request->user()->id, 'counted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'Cycle count captured. Variance is pending independent approval and has not changed stock or valuation.');
    }

    public function approveCycleCount(Request $request, int $count)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.adjust.approve');
        $companyId = CompanyAuthorizer::activeCompanyId($request); $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate(['approval_notes' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $count, $companyId, $branchId, $data) {
            $record = DB::table('stock_bin_cycle_counts')->where('company_id', $companyId)->where('id', $count)->lockForUpdate()->first();
            abort_unless($record, 404); abort_unless($record->status === 'pending', 409, 'This cycle count has already been resolved.');
            abort_if((int) $record->created_by === (int) $request->user()->id, 403, 'The counter cannot approve their own cycle count.');
            $bin = WarehouseBin::where('company_id', $companyId)->where('is_active', true)
                ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
                ->lockForUpdate()->findOrFail($record->warehouse_bin_id);
            if ($bin->bin_type === 'quarantine') abort(409, 'Quarantine bins cannot be cycle-count adjusted.');
            $product = Product::where('company_id', $companyId)->lockForUpdate()->findOrFail($record->product_id);
            $current = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)->where('warehouse_bin_id', $bin->id)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
            if (abs($current - (float) $record->expected_quantity) > 0.0005) throw ValidationException::withMessages(['count' => 'Bin stock changed after the count was captured. Perform a fresh physical count.']);
            $variance = round((float) $record->counted_quantity - $current, 3);
            $reserved = $this->reservedBinQuantity($companyId, (int) $bin->id, (int) $product->id);
            if ((float) $record->counted_quantity + 0.0005 < $reserved) {
                throw ValidationException::withMessages(['count' => 'The physical count is below stock reserved for approved sales orders. Resolve the allocations before approving this variance.']);
            }
            if (abs($variance) > 0.0005) {
                InventoryLedger::record($companyId, (int) $bin->warehouse_id, (int) $product->id, $variance > 0 ? 'adjustment_in' : 'adjustment_out', abs($variance), (float) ($product->standard_cost ?? 0), (int) $request->user()->id, 'bin_cycle_count', $count, $data['approval_notes']);
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $bin->warehouse_id, 'warehouse_bin_id' => $bin->id, 'product_id' => $product->id,
                    'movement_type' => $variance > 0 ? 'cycle_count_in' : 'cycle_count_out', 'quantity' => abs($variance),
                    'reference_type' => 'bin_cycle_count', 'reference_id' => $count, 'created_by' => $request->user()->id,
                    'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('stock_bin_cycle_counts')->where('id', $count)->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approval_notes' => $data['approval_notes'], 'approved_at' => now(), 'updated_at' => now()]);
        });
        return back()->with('status', 'Cycle count approved. Variance and inventory valuation posting recorded.');
    }


    public function saveReplenishmentRule(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'pick_bin_id' => ['required', 'integer', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->where('bin_type', 'pick'))],
            'reserve_bin_id' => ['required', 'integer', 'different:pick_bin_id', Rule::exists('warehouse_bins', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->where('bin_type', 'reserve'))],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->where('track_stock', true))],
            'minimum_quantity' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'maximum_quantity' => ['required', 'numeric', 'gt:minimum_quantity', 'max:100000000'],
        ]);
        $bins = WarehouseBin::where('company_id', $companyId)->where('is_active', true)
            ->whereIn('id', [$data['pick_bin_id'], $data['reserve_bin_id']])
            ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
            ->lockForUpdate()->get()->keyBy('id');
        abort_unless($bins->count() === 2, 422, 'Both replenishment bins must be in the active company and branch.');
        $pick = $bins->get((int) $data['pick_bin_id']);
        $reserve = $bins->get((int) $data['reserve_bin_id']);
        if ((int) $pick->warehouse_id !== (int) $reserve->warehouse_id) {
            throw ValidationException::withMessages(['reserve_bin_id' => 'Pick and reserve bins must belong to the same warehouse.']);
        }
        DB::table('bin_replenishment_rules')->updateOrInsert(
            ['company_id' => $companyId, 'pick_bin_id' => $pick->id, 'product_id' => $data['product_id']],
            ['warehouse_id' => $pick->warehouse_id, 'reserve_bin_id' => $reserve->id,
             'minimum_quantity' => round((float) $data['minimum_quantity'], 3),
             'maximum_quantity' => round((float) $data['maximum_quantity'], 3),
             'is_active' => true, 'created_by' => $request->user()->id,
             'created_at' => now(), 'updated_at' => now()]
        );
        return back()->with('status', 'Pick-bin replenishment rule saved.');
    }

    public function replenishBin(Request $request, int $rule)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($request, $rule, $companyId, $branchId) {
            $record = DB::table('bin_replenishment_rules')->where('company_id', $companyId)
                ->where('is_active', true)->where('id', $rule)->lockForUpdate()->first();
            abort_unless($record, 404);
            $bins = WarehouseBin::where('company_id', $companyId)->where('is_active', true)
                ->whereIn('id', [$record->pick_bin_id, $record->reserve_bin_id])
                ->whereHas('warehouse', fn ($q) => $q->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))
                ->lockForUpdate()->get()->keyBy('id');
            abort_unless($bins->count() === 2, 404);
            $pick = $bins->get((int) $record->pick_bin_id);
            $reserve = $bins->get((int) $record->reserve_bin_id);
            abort_unless((int) $pick->warehouse_id === (int) $record->warehouse_id && (int) $reserve->warehouse_id === (int) $record->warehouse_id, 409);
            $product = Product::where('company_id', $companyId)->where('track_stock', true)->lockForUpdate()->findOrFail($record->product_id);
            $balance = fn ($binId) => (float) DB::table('stock_bin_movements')
                ->where('company_id', $companyId)->where('warehouse_id', $record->warehouse_id)
                ->where('warehouse_bin_id', $binId)->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")
                ->value('balance');
            $pickOnHand = $balance($pick->id);
            $reserveOnHand = max(0, $balance($reserve->id) - $this->reservedBinQuantity($companyId, (int) $reserve->id, (int) $product->id));
            if ($pickOnHand > (float) $record->minimum_quantity + 0.0005) {
                throw ValidationException::withMessages(['rule' => 'Pick-bin stock is above its minimum; replenishment is not currently required.']);
            }
            $quantity = round(min(max(0, (float) $record->maximum_quantity - $pickOnHand), max(0, $reserveOnHand)), 3);
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['rule' => 'No reserve stock is available to replenish this pick bin.']);
            }
            $now = now();
            foreach ([[$reserve, 'transfer_out'], [$pick, 'transfer_in']] as [$bin, $type]) {
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $record->warehouse_id,
                    'warehouse_bin_id' => $bin->id, 'product_id' => $product->id,
                    'movement_type' => $type, 'quantity' => $quantity,
                    'reference_type' => 'bin_replenishment', 'reference_id' => $record->id,
                    'created_by' => $request->user()->id, 'occurred_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
        return back()->with('status', 'Pick bin replenished from reserve stock. Warehouse on-hand and inventory valuation were unchanged.');
    }

}
