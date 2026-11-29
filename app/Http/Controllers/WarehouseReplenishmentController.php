<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Support\CompanyAuthorizer;
use App\Support\InventoryLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WarehouseReplenishmentController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $warehouses = Warehouse::where('company_id', $companyId)->where('is_active', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get();
        $warehouseId = $request->integer('warehouse_id') ?: $warehouses->first()?->id;
        abort_unless(!$warehouseId || $warehouses->contains('id', $warehouseId), 404);
        $products = Product::where('company_id', $companyId)->where('is_active', true)->where('track_stock', true)
            ->with(['barcodeAliases'])->orderBy('name')->get();
        $levels = DB::table('warehouse_replenishment_levels')->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)->where('is_active', true)->get()->keyBy('product_id');
        $plan = $products->map(function ($product) use ($companyId, $warehouseId, $levels) {
            $level = $levels->get($product->id);
            $onHand = $warehouseId ? InventoryLedger::onHand($companyId, (int) $warehouseId, (int) $product->id) : 0;
            $reserved = $warehouseId ? (float) DB::table('sales_order_lines')
                ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_lines.sales_order_id')
                ->where('sales_orders.company_id', $companyId)->where('sales_orders.warehouse_id', $warehouseId)
                ->where('sales_order_lines.product_id', $product->id)->where('sales_orders.status', 'approved')
                ->sum('sales_order_lines.quantity') : 0;
            $incoming = $warehouseId ? (float) DB::table('purchase_order_lines')
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.purchase_order_id')
                ->where('purchase_orders.company_id', $companyId)->where('purchase_orders.warehouse_id', $warehouseId)
                ->where('purchase_order_lines.product_id', $product->id)
                ->whereIn('purchase_orders.status', ['submitted', 'approved', 'partially_received'])
                ->selectRaw('COALESCE(SUM(GREATEST(quantity_ordered - quantity_received, 0)), 0) as outstanding')->value('outstanding') : 0;
            $available = round($onHand - $reserved, 3);
            $projected = round($available + $incoming, 3);
            $minimum = (float) ($level->minimum_stock ?? 0);
            $maximum = (float) ($level->maximum_stock ?? 0);
            $reorderPoint = (float) ($level->reorder_point ?? 0);
            return (object) [
                'product' => $product, 'level' => $level, 'on_hand' => $onHand,
                'reserved' => $reserved, 'available' => $available, 'incoming' => $incoming,
                'projected' => $projected, 'minimum' => $minimum, 'maximum' => $maximum,
                'reorder_point' => $reorderPoint,
                'suggested' => ($level && $projected <= $reorderPoint) ? max(0, round($maximum - $projected, 3)) : 0,
            ];
        });
        $suppliers = Supplier::where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get();
        return view('inventory.replenishment.index', compact('warehouses', 'warehouseId', 'plan', 'suppliers'));
    }

    public function saveLevel(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->when($branchId, fn ($w) => $w->where('branch_id', $branchId)))],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('track_stock', true))],
            'minimum_stock' => ['required', 'numeric', 'min:0'],
            'maximum_stock' => ['required', 'numeric', 'gt:0'],
            'reorder_point' => ['required', 'numeric', 'min:0'],
        ]);
        if ((float) $data['maximum_stock'] < (float) $data['minimum_stock'] || (float) $data['reorder_point'] > (float) $data['maximum_stock']) {
            throw ValidationException::withMessages(['maximum_stock' => 'Maximum stock must be at least minimum stock, and reorder point cannot exceed maximum stock.']);
        }
        DB::table('warehouse_replenishment_levels')->updateOrInsert(
            ['company_id' => $companyId, 'warehouse_id' => $data['warehouse_id'], 'product_id' => $data['product_id']],
            ['minimum_stock' => $data['minimum_stock'], 'maximum_stock' => $data['maximum_stock'],
                'reorder_point' => $data['reorder_point'], 'is_active' => true,
                'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()]
        );
        return redirect()->route('inventory.replenishment.index', ['warehouse_id' => $data['warehouse_id']])->with('status', 'Warehouse replenishment levels saved.');
    }

    public function createPurchaseOrder(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'procurement.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        // Ignore untouched recommendation rows; the form includes product IDs for every row.
        $selectedLines = collect($request->input('lines', []))->filter(function ($line) {
            return is_array($line) && isset($line['quantity']) && is_numeric($line['quantity']) && (float) $line['quantity'] > 0;
        })->all();
        $request->merge(['lines' => $selectedLines]);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->when($branchId, fn ($w) => $w->where('branch_id', $branchId)) )],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'expected_date' => ['nullable', 'date', 'after_or_equal:today'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('track_stock', true)->where('is_active', true))],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        $order = DB::transaction(function () use ($data, $companyId, $request) {
            $warehouse = Warehouse::where('company_id', $companyId)->lockForUpdate()->findOrFail($data['warehouse_id']);
            $lines = collect($data['lines']);
            $subtotal = 0;
            $order = PurchaseOrder::create([
                'company_id' => $companyId, 'supplier_id' => $data['supplier_id'], 'warehouse_id' => $warehouse->id,
                'order_number' => 'PO-' . now()->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                'order_date' => now()->toDateString(), 'expected_date' => $data['expected_date'] ?? null,
                'status' => 'draft', 'currency' => 'PGK', 'notes' => 'Generated from warehouse replenishment plan.',
                'subtotal' => 0, 'tax_total' => 0, 'total' => 0, 'created_by' => $request->user()->id,
            ]);
            foreach ($lines as $line) {
                $product = Product::where('company_id', $companyId)->where('track_stock', true)->lockForUpdate()->findOrFail($line['product_id']);
                $level = DB::table('warehouse_replenishment_levels')->where('company_id', $companyId)
                    ->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->where('is_active', true)->first();
                if (!$level) throw ValidationException::withMessages(['lines' => "Set replenishment levels for {$product->sku} before ordering."]);
                $onHand = InventoryLedger::onHand($companyId, (int) $warehouse->id, (int) $product->id);
                $reserved = (float) DB::table('sales_order_lines')->join('sales_orders', 'sales_orders.id', '=', 'sales_order_lines.sales_order_id')
                    ->where('sales_orders.company_id', $companyId)->where('sales_orders.warehouse_id', $warehouse->id)
                    ->where('sales_order_lines.product_id', $product->id)->where('sales_orders.status', 'approved')->sum('sales_order_lines.quantity');
                $incoming = (float) DB::table('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.purchase_order_id')
                    ->where('purchase_orders.company_id', $companyId)->where('purchase_orders.warehouse_id', $warehouse->id)
                    ->where('purchase_order_lines.product_id', $product->id)->whereIn('purchase_orders.status', ['submitted', 'approved', 'partially_received'])
                    ->selectRaw('COALESCE(SUM(GREATEST(quantity_ordered - quantity_received, 0)), 0) as outstanding')->value('outstanding');
                $projected = round($onHand - $reserved + $incoming, 3);
                $suggested = $projected <= (float) $level->reorder_point
                    ? max(0, round((float) $level->maximum_stock - $projected, 3))
                    : 0;
                if ((float) $line['quantity'] > $suggested + 0.0005) {
                    throw ValidationException::withMessages(['lines' => "Requested quantity for {$product->sku} exceeds the current replenishment suggestion ({$suggested}). Refresh the plan."]);
                }
                $cost = (float) $product->standard_cost;
                $total = round((float) $line['quantity'] * $cost, 2);
                $subtotal += $total;
                PurchaseOrderLine::create(['purchase_order_id' => $order->id, 'product_id' => $product->id,
                    'quantity_ordered' => $line['quantity'], 'quantity_received' => 0, 'unit_cost' => $cost, 'line_total' => $total]);
            }
            $order->update(['subtotal' => $subtotal, 'total' => $subtotal]);
            return $order;
        });
        return redirect()->route('procurement.orders.index')->with('status', "Draft purchase order {$order->order_number} created from replenishment plan. Submit it for approval.");
    }
}
