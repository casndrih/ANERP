<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use App\Services\PngProcurementTaxCalculator;
use App\Support\CompanyAuthorizer;
use App\Support\InventoryLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesOrderController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $orders = SalesOrder::with(['customer', 'warehouse', 'lines.product', 'invoice', 'dispatches.lines.orderLine.product', 'dispatches.podAttachments', 'dispatches.variances.reporter', 'dispatches.variances.reviewer', 'dispatches.variances.sourceBin', 'dispatches.variances.quarantineBin', 'binAllocations.orderLine.product', 'binAllocations.warehouseBin'])
            ->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest('order_date')->paginate(25);

        return view('sales.orders.index', [
            'orders' => $orders,
            'customers' => Customer::where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'warehouses' => Warehouse::where('company_id', $companyId)->where('is_active', true)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get(),
            'products' => Product::where('company_id', $companyId)->where('is_active', true)->where('track_stock', true)->orderBy('name')->get(),
            'assignedBranchId' => $branchId,
        ]);
    }

    public function exportBackorders(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        $dispatched = DB::table('sales_dispatch_lines as lines')
            ->join('sales_dispatches as dispatches', 'dispatches.id', '=', 'lines.sales_dispatch_id')
            ->whereIn('dispatches.status', ['dispatched', 'delivered'])
            ->select('lines.sales_order_line_id')
            ->selectRaw('SUM(lines.quantity) AS dispatched_quantity')
            ->groupBy('lines.sales_order_line_id');
        $prepared = DB::table('sales_dispatch_lines as lines')
            ->join('sales_dispatches as dispatches', 'dispatches.id', '=', 'lines.sales_dispatch_id')
            ->where('dispatches.status', 'prepared')
            ->select('lines.sales_order_line_id')
            ->selectRaw('SUM(lines.quantity) AS prepared_quantity')
            ->groupBy('lines.sales_order_line_id');

        $rows = DB::table('sales_order_lines as lines')
            ->join('sales_orders as orders', 'orders.id', '=', 'lines.sales_order_id')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->join('products', 'products.id', '=', 'lines.product_id')
            ->leftJoinSub($dispatched, 'shipped', 'shipped.sales_order_line_id', '=', 'lines.id')
            ->leftJoinSub($prepared, 'picking', 'picking.sales_order_line_id', '=', 'lines.id')
            ->leftJoin('customer_invoices as invoices', 'invoices.id', '=', 'orders.customer_invoice_id')
            ->where('orders.company_id', $companyId)->where('orders.status', 'fulfilled')
            ->when($branchId, fn ($query) => $query->where('orders.branch_id', $branchId))
            ->select([
                'orders.order_number', 'orders.order_date', 'orders.due_date',
                'customers.code as customer_code', 'customers.name as customer_name',
                'products.sku', 'products.name as product_name',
                'lines.quantity as ordered_quantity', 'lines.unit_price',
                'invoices.invoice_number', 'invoices.status as invoice_status',
            ])
            ->selectRaw('COALESCE(shipped.dispatched_quantity, 0) AS dispatched_quantity')
            ->selectRaw('COALESCE(picking.prepared_quantity, 0) AS prepared_quantity')
            ->selectRaw('CASE WHEN lines.quantity - COALESCE(shipped.dispatched_quantity, 0) - COALESCE(picking.prepared_quantity, 0) > 0 THEN lines.quantity - COALESCE(shipped.dispatched_quantity, 0) - COALESCE(picking.prepared_quantity, 0) ELSE 0 END AS backorder_quantity')
            ->whereRaw('lines.quantity - COALESCE(shipped.dispatched_quantity, 0) - COALESCE(picking.prepared_quantity, 0) > 0.0005')
            ->orderBy('orders.order_date')->orderBy('orders.order_number')->orderBy('products.name')->get();

        return response()->streamDownload(function () use ($rows) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'Sales order', 'Order date', 'Due date', 'Customer code', 'Customer',
                'SKU', 'Product', 'Ordered quantity', 'Dispatched quantity',
                'Prepared quantity', 'Backordered quantity', 'Unit price (PGK)',
                'Invoice number', 'Invoice status',
            ]);
            foreach ($rows as $row) {
                fputcsv($output, [
                    $row->order_number, $row->order_date, $row->due_date,
                    $row->customer_code, $row->customer_name, $row->sku, $row->product_name,
                    number_format((float) $row->ordered_quantity, 3, '.', ''),
                    number_format((float) $row->dispatched_quantity, 3, '.', ''),
                    number_format((float) $row->prepared_quantity, 3, '.', ''),
                    number_format((float) $row->backorder_quantity, 3, '.', ''),
                    number_format((float) $row->unit_price, 2, '.', ''),
                    $row->invoice_number, $row->invoice_status,
                ]);
            }
            fclose($output);
        }, 'sales-backorders-' . now()->format('Ymd-His') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'order_number' => ['required', 'string', 'max:80', Rule::unique('sales_orders')->where(fn ($q) => $q->where('company_id', $companyId))],
            'order_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'gst_treatment' => ['required', Rule::in(['standard', 'zero_rated', 'exempt', 'out_of_scope'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true)->where('track_stock', true))],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $branchId = CompanyAuthorizer::activeBranchId($request);
        $warehouse = Warehouse::where('company_id', $companyId)->where('is_active', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->findOrFail($data['warehouse_id']);
        $company = Company::findOrFail($companyId);
        $calculator = new PngProcurementTaxCalculator();

        DB::transaction(function () use ($data, $companyId, $warehouse, $company, $calculator, $request) {
            $order = SalesOrder::create([
                'company_id' => $companyId, 'branch_id' => $warehouse->branch_id,
                'customer_id' => $data['customer_id'], 'warehouse_id' => $warehouse->id,
                'order_number' => $data['order_number'], 'order_date' => $data['order_date'],
                'due_date' => $data['due_date'] ?? null, 'status' => 'draft',
                'gst_treatment' => $data['gst_treatment'], 'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $netTotal = 0.0;
            $gstTotal = 0.0;
            $grossTotal = 0.0;
            $gstRate = 0.0;
            $customer = Customer::where('company_id',$companyId)->where('is_active',true)->findOrFail($data['customer_id']);
            $priceList = null;
            if ($customer->price_list_id) {
                $priceList = DB::table('customer_price_lists')->where('company_id',$companyId)->where('id',$customer->price_list_id)->where('is_active',true)
                    ->where(fn($q)=>$q->whereNull('starts_on')->orWhereDate('starts_on','<=',$data['order_date']))
                    ->where(fn($q)=>$q->whereNull('ends_on')->orWhereDate('ends_on','>=',$data['order_date']))->first();
                abort_unless($priceList,422,'Assigned customer price list is inactive or outside its effective dates.');
            }
            foreach ($data['lines'] as $row) {
                $product=Product::where('company_id',$companyId)->where('is_active',true)->where('track_stock',true)->findOrFail($row['product_id']);
                $listPrice=(float)$product->selling_price;
                if($priceList){$configured=DB::table('customer_price_list_items')->where('company_id',$companyId)->where('price_list_id',$priceList->id)->where('product_id',$product->id)->value('unit_price');if($configured===null)throw ValidationException::withMessages(['lines'=>"No price configured for {$product->sku} in the customer price list."]);$listPrice=(float)$configured;}
                $submitted=round((float)$row['unit_price'],2);
                if(abs($submitted-$listPrice)>0.005){CompanyAuthorizer::requirePermission($request,'sales.price.override');$listPrice=$submitted;}
                $discount=round((float)($row['discount_percent']??0),2);
                if($discount>(float)$customer->max_discount_percent+0.0001)throw ValidationException::withMessages(['lines'=>"Discount for {$product->sku} exceeds customer ceiling of {$customer->max_discount_percent}%."]);
                $unitPrice=round($listPrice*(1-$discount/100),2);$net=round((float)$row['quantity']*$unitPrice,2);
                $tax=$calculator->domesticSupply($net,$data['gst_treatment'],(bool)$company->gst_registered);$quantity=round((float)$row['quantity'],3);
                $gstTotal+=$tax['gst_amount'];$netTotal+=$net;$grossTotal+=$tax['total'];$gstRate=$tax['gst_rate'];
                $order->lines()->create(['product_id'=>$product->id,'quantity'=>$quantity,'list_price'=>$listPrice,'discount_percent'=>$discount,'unit_price'=>$unitPrice,'net_amount'=>$net,'gst_rate'=>$tax['gst_rate'],'gst_amount'=>$tax['gst_amount'],'total_amount'=>$tax['total']]);
            }
            $order->update([
                'net_amount' => round($netTotal, 2), 'gst_rate' => $gstRate,
                'gst_amount' => round($gstTotal, 2), 'total_amount' => round($grossTotal, 2),
            ]);
        });

        return back()->with('status', 'Sales order saved as a draft. Stock is not issued until an approved order is fulfilled.');
    }

    public function approve(Request $request, int $order)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.approve');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        DB::transaction(function () use ($order, $companyId, $branchId, $request) {
            $document = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->with('lines')->lockForUpdate()->findOrFail($order);
            abort_unless($document->status === 'draft', 409, 'Only draft sales orders can be approved.');
            abort_if((int) $document->created_by === (int) $request->user()->id, 403, 'The sales order creator cannot approve their own order.');

            foreach ($document->lines as $line) {
                Product::where('company_id', $companyId)->whereKey($line->product_id)->lockForUpdate()->firstOrFail();
                $onHand = InventoryLedger::onHand($companyId, (int) $document->warehouse_id, (int) $line->product_id);
                $reserved = $this->otherReservedWarehouseQuantity($companyId, (int) $document->warehouse_id, (int) $line->product_id, (int) $document->id);
                $available = round($onHand - $reserved, 3);
                if ((float) $line->quantity > $available + 0.0005) {
                    throw ValidationException::withMessages(['stock' => "Insufficient unreserved stock for {$line->product?->name}. Available: {$available}."]);
                }
                $this->allocateOrderLineToBins(
                    $companyId, (int) $document->warehouse_id, (int) $document->id,
                    (int) $line->id, (int) $line->product_id, (float) $line->quantity, (int) $request->user()->id
                );
            }

            $document->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
        });

        return back()->with('status', 'Sales order approved and stock reserved against competing approved orders.');
    }

    public function fulfill(Request $request, int $order)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        DB::transaction(function () use ($order, $companyId, $branchId, $request) {
            $document = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->with(['lines.product', 'customer'])->lockForUpdate()->findOrFail($order);
            abort_unless($document->status === 'approved', 409, 'Only approved sales orders can be fulfilled.');
            abort_if((int) $document->created_by === (int) $request->user()->id, 403, 'The sales order creator cannot fulfil their own order.');
            abort_if((int) $document->approved_by === (int) $request->user()->id, 403, 'The sales order approver cannot fulfil the same order.');

            $warehouse = Warehouse::where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($document->warehouse_id);
            $branch = $warehouse->branch_id;
            foreach ($document->lines as $line) {
                Product::where('company_id', $companyId)->whereKey($line->product_id)->lockForUpdate()->firstOrFail();
                $onHand = InventoryLedger::onHand($companyId, (int) $warehouse->id, (int) $line->product_id);
                $otherReserved = $this->otherReservedWarehouseQuantity($companyId, (int) $warehouse->id, (int) $line->product_id, (int) $document->id);
                if ((float) $line->quantity > round($onHand - $otherReserved, 3) + 0.0005) {
                    throw ValidationException::withMessages(['stock' => "Reserved stock for {$line->product?->name} is no longer available. Replenish or cancel another order first."]);
                }
            }

            $revenue = Account::firstOrCreate(
                ['company_id' => $companyId, 'account_code' => '4000'],
                ['name' => 'Sales revenue', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]
            );
            abort_unless($revenue->account_type === 'income' && $revenue->normal_balance === 'credit', 422, 'Revenue control account 4000 must be a credit-normal income account.');

            $invoiceNumber = 'SO-INV-' . strtoupper(Str::random(12));
            $invoice = CustomerInvoice::create([
                'company_id' => $companyId, 'branch_id' => $branch,
                'customer_id' => $document->customer_id, 'sales_order_id' => $document->id,
                'revenue_account_id' => $revenue->id, 'invoice_number' => $invoiceNumber,
                'invoice_date' => now()->toDateString(), 'due_date' => $document->due_date,
                'amount' => $document->total_amount, 'net_amount' => $document->net_amount,
                'gst_treatment' => $document->gst_treatment, 'gst_rate' => $document->gst_rate,
                'gst_amount' => $document->gst_amount, 'currency' => 'PGK',
                'description' => 'Sales order ' . $document->order_number,
                'status' => 'draft', 'created_by' => $request->user()->id,
            ]);

            foreach ($document->lines as $line) {
                DB::table('customer_invoice_lines')->insert([
                    'customer_invoice_id' => $invoice->id, 'sales_order_line_id' => $line->id,
                    'product_id' => $line->product_id,
                    'description' => $line->product?->name ?? 'Sales item',
                    'quantity' => $line->quantity, 'unit_price' => $line->unit_price,
                    'net_amount' => $line->net_amount, 'gst_rate' => $line->gst_rate,
                    'gst_amount' => $line->gst_amount, 'total_amount' => $line->total_amount,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $document->update([
                'status' => 'fulfilled', 'customer_invoice_id' => $invoice->id,
                'fulfilled_by' => $request->user()->id, 'fulfilled_at' => now(),
            ]);
        });

        return back()->with('status', 'Sales order prepared for warehouse dispatch. Stock will be issued only when each picked dispatch is confirmed; a draft customer invoice is ready.');
    }

    public function cancel(Request $request, int $order)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($order, $companyId, $branchId, $request) {
            $document = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($order);
            abort_unless(in_array($document->status, ['draft', 'approved'], true), 409, 'Only draft or approved sales orders can be cancelled.');
            DB::table('sales_order_bin_allocations')->where('company_id', $companyId)
                ->where('sales_order_id', $document->id)->where('status', 'reserved')
                ->update(['status' => 'released', 'released_at' => now(), 'updated_at' => now()]);
            $document->update(['status' => 'cancelled', 'cancelled_by' => $request->user()->id, 'cancelled_at' => now()]);
        });
        return back()->with('status', 'Sales order cancelled; its reserved stock is released.');
    }

    private function otherReservedWarehouseQuantity(int $companyId, int $warehouseId, int $productId, int $excludeOrderId): float
    {
        $issued = DB::table('sales_dispatch_lines as sdl')
            ->join('sales_dispatches as sd', 'sd.id', '=', 'sdl.sales_dispatch_id')
            ->whereIn('sd.status', ['dispatched', 'delivered'])
            ->select('sdl.sales_order_line_id')
            ->selectRaw('SUM(sdl.quantity) AS issued_quantity')
            ->groupBy('sdl.sales_order_line_id');

        return (float) DB::table('sales_order_lines as sol')
            ->join('sales_orders as so', 'so.id', '=', 'sol.sales_order_id')
            ->leftJoinSub($issued, 'issued', 'issued.sales_order_line_id', '=', 'sol.id')
            ->where('so.company_id', $companyId)->where('so.warehouse_id', $warehouseId)
            ->where('sol.product_id', $productId)->whereIn('so.status', ['approved', 'fulfilled'])
            ->where('so.id', '!=', $excludeOrderId)
            ->selectRaw('COALESCE(SUM(CASE WHEN sol.quantity - COALESCE(issued.issued_quantity, 0) > 0 THEN sol.quantity - COALESCE(issued.issued_quantity, 0) ELSE 0 END), 0) AS reserved_quantity')
            ->value('reserved_quantity');
    }

    private function allocateOrderLineToBins(
        int $companyId, int $warehouseId, int $orderId, int $orderLineId,
        int $productId, float $quantity, int $userId
    ): void {
        $hasBins = DB::table('warehouse_bins')->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)->where('is_active', true)->exists();
        if (!$hasBins) return;

        $bins = DB::table('warehouse_bins')->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)->where('is_active', true)
            ->whereIn('bin_type', ['pick', 'reserve'])
            ->orderByRaw("CASE WHEN bin_type = 'pick' THEN 0 ELSE 1 END")
            ->orderBy('code')->lockForUpdate()->get();
        if ($bins->isEmpty()) {
            throw ValidationException::withMessages(['stock' => 'This warehouse has bins configured but no active pick or reserve bins for sales allocation.']);
        }

        $binIds = $bins->pluck('id')->all();
        $in = "movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return')";
        $out = "movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out')";
        $balances = DB::table('stock_bin_movements')->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)->where('product_id', $productId)->whereIn('warehouse_bin_id', $binIds)
            ->select('warehouse_bin_id')
            ->selectRaw("SUM(CASE WHEN {$in} THEN quantity WHEN {$out} THEN -quantity ELSE 0 END) AS balance")
            ->groupBy('warehouse_bin_id')->pluck('balance', 'warehouse_bin_id');

        $reserved = DB::table('sales_order_bin_allocations as a')
            ->join('sales_orders as so', 'so.id', '=', 'a.sales_order_id')
            ->where('a.company_id', $companyId)->where('a.warehouse_id', $warehouseId)
            ->where('a.product_id', $productId)->where('a.status', 'reserved')
            ->whereIn('so.status', ['approved', 'fulfilled'])->where('so.id', '!=', $orderId)
            ->select('a.warehouse_bin_id')->selectRaw('SUM(a.reserved_quantity - a.picked_quantity) AS reserved_quantity')
            ->groupBy('a.warehouse_bin_id')->pluck('reserved_quantity', 'a.warehouse_bin_id');

        $remaining = round($quantity, 3);
        $availableByBin = [];
        $availableTotal = 0.0;
        foreach ($bins as $bin) {
            $available = max(0, (float) ($balances[$bin->id] ?? 0) - (float) ($reserved[$bin->id] ?? 0));
            $availableByBin[$bin->id] = $available;
            $availableTotal += $available;
        }
        if ($remaining > $availableTotal + 0.0005) {
            throw ValidationException::withMessages([
                'stock' => 'Insufficient unreserved stock in active pick / reserve bins. Bin-available quantity: '.number_format($availableTotal, 3, '.', '').'.',
            ]);
        }

        $branchId = DB::table('sales_orders')->where('id', $orderId)->value('branch_id');
        foreach ($bins as $bin) {
            if ($remaining <= 0.0005) break;
            $take = round(min($remaining, $availableByBin[$bin->id]), 3);
            if ($take <= 0) continue;
            DB::table('sales_order_bin_allocations')->insert([
                'company_id' => $companyId, 'branch_id' => $branchId,
                'sales_order_id' => $orderId, 'sales_order_line_id' => $orderLineId,
                'warehouse_id' => $warehouseId, 'warehouse_bin_id' => $bin->id, 'product_id' => $productId,
                'reserved_quantity' => $take, 'picked_quantity' => 0, 'status' => 'reserved',
                'allocated_by' => $userId, 'allocated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $remaining = round($remaining - $take, 3);
        }
    }

}
