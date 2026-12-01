<?php

namespace App\Http\Controllers;

use App\Models\CustomerInvoice;
use App\Models\SalesDispatch;
use App\Models\SalesOrder;
use App\Support\CompanyAuthorizer;
use App\Support\InventoryLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesDispatchController extends Controller
{
    public function store(Request $request, int $order)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'dispatch_number' => ['required', 'string', 'max:80', Rule::unique('sales_dispatches')->where(fn ($q) => $q->where('company_id', $companyId))],
            'carrier_name' => ['nullable', 'string', 'max:160'],
            'vehicle_reference' => ['nullable', 'string', 'max:100'],
            'dispatch_notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.sales_order_line_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0'],
        ]);

        $data['lines'] = collect($data['lines'])->filter(fn ($row) => isset($row['quantity']) && $row['quantity'] !== '' && (float) $row['quantity'] > 0)->values()->all();
        if (count($data['lines']) === 0) {
            throw ValidationException::withMessages(['lines' => 'Enter a quantity for at least one order line.']);
        }

        DB::transaction(function () use ($data, $order, $companyId, $branchId, $request) {
            $document = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->with('lines')->lockForUpdate()->findOrFail($order);
            abort_unless($document->status === 'fulfilled', 409, 'Dispatches can only be created for fulfilled sales orders.');
            $dispatch = SalesDispatch::create([
                'company_id' => $companyId, 'branch_id' => $document->branch_id,
                'sales_order_id' => $document->id, 'dispatch_number' => $data['dispatch_number'],
                'status' => 'prepared', 'carrier_name' => $data['carrier_name'] ?? null,
                'vehicle_reference' => $data['vehicle_reference'] ?? null,
                'dispatch_notes' => $data['dispatch_notes'] ?? null, 'created_by' => $request->user()->id,
            ]);

            foreach ($data['lines'] as $row) {
                $line = $document->lines->firstWhere('id', (int) $row['sales_order_line_id']);
                if (!$line) {
                    throw ValidationException::withMessages(['lines' => 'A selected line does not belong to this sales order.']);
                }
                $alreadyAllocated = (float) DB::table('sales_dispatch_lines')
                    ->join('sales_dispatches', 'sales_dispatches.id', '=', 'sales_dispatch_lines.sales_dispatch_id')
                    ->where('sales_dispatches.sales_order_id', $document->id)
                    ->whereIn('sales_dispatches.status', ['prepared', 'dispatched', 'delivered'])
                    ->where('sales_dispatch_lines.sales_order_line_id', $line->id)
                    ->sum('sales_dispatch_lines.quantity');
                if ((float) $row['quantity'] > (float) $line->quantity - $alreadyAllocated + 0.0005) {
                    throw ValidationException::withMessages(['lines' => 'Dispatch quantity exceeds the remaining undelivered quantity for '.$line->product?->name.'.']);
                }
                $dispatch->lines()->create([
                    'sales_order_line_id' => $line->id,
                    'quantity' => round((float) $row['quantity'], 3),
                ]);
            }
        });

        return back()->with('status', 'Dispatch manifest prepared. Confirm dispatch when the goods leave the warehouse.');
    }


    public function exportPickList(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        $manifest = SalesDispatch::where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with(['order.customer', 'order.warehouse', 'lines.orderLine.product'])
            ->findOrFail($dispatch);
        abort_unless($manifest->status === 'prepared', 409, 'Pick lists are only available for prepared dispatch manifests.');

        $lineIds = $manifest->lines->pluck('sales_order_line_id')->all();
        $allocations = DB::table('sales_order_bin_allocations as a')
            ->join('warehouse_bins as b', 'b.id', '=', 'a.warehouse_bin_id')
            ->where('a.company_id', $companyId)->where('a.sales_order_id', $manifest->sales_order_id)
            ->whereIn('a.sales_order_line_id', $lineIds)->where('a.status', 'reserved')
            ->select('a.*', 'b.code as bin_code', 'b.barcode as bin_barcode', 'b.bin_type')
            ->orderByRaw("CASE WHEN b.bin_type = 'pick' THEN 0 ELSE 1 END")
            ->orderBy('b.code')->get()->groupBy('sales_order_line_id');

        $pickedByBin = DB::table('sales_dispatch_pick_scans as scans')
            ->join('sales_dispatch_lines as dispatch_lines', 'dispatch_lines.id', '=', 'scans.sales_dispatch_line_id')
            ->where('scans.sales_dispatch_id', $manifest->id)
            ->whereNotNull('scans.warehouse_bin_id')
            ->select('dispatch_lines.sales_order_line_id', 'scans.warehouse_bin_id')
            ->selectRaw('SUM(scans.quantity) AS picked_quantity')
            ->groupBy('dispatch_lines.sales_order_line_id', 'scans.warehouse_bin_id')
            ->get()->keyBy(fn ($row) => $row->sales_order_line_id.'|'.$row->warehouse_bin_id);

        return response()->streamDownload(function () use ($manifest, $allocations, $pickedByBin) {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'Dispatch manifest', 'Sales order', 'Customer', 'Warehouse',
                'Product SKU', 'Product', 'Bin', 'Bin barcode', 'Bin type',
                'Manifest quantity', 'Picked on this manifest', 'Manifest quantity remaining',
                'Bin allocation quantity', 'Picked from this bin on this manifest',
                'Allocation quantity remaining', 'Suggested pick quantity',
            ]);

            foreach ($manifest->lines as $line) {
                $orderLine = $line->orderLine;
                $remainingToPick = max(0, round((float) $line->quantity - (float) $line->picked_quantity, 3));
                $lineAllocations = $allocations->get($line->sales_order_line_id, collect());

                if ($lineAllocations->isEmpty()) {
                    fputcsv($output, [
                        $manifest->dispatch_number, $manifest->order?->order_number,
                        $manifest->order?->customer?->name, $manifest->order?->warehouse?->code,
                        $orderLine?->product?->sku, $orderLine?->product?->name,
                        'UNALLOCATED', '', '', number_format((float) $line->quantity, 3, '.', ''),
                        number_format((float) $line->picked_quantity, 3, '.', ''),
                        number_format($remainingToPick, 3, '.', ''),
                        '0.000', '0.000', '0.000', number_format($remainingToPick, 3, '.', ''),
                    ]);
                    continue;
                }

                foreach ($lineAllocations as $allocation) {
                    $scan = $pickedByBin->get($line->sales_order_line_id.'|'.$allocation->warehouse_bin_id);
                    $pickedFromBin = (float) ($scan->picked_quantity ?? 0);
                    $allocationRemaining = max(0, round((float) $allocation->reserved_quantity - (float) $allocation->picked_quantity, 3));
                    $suggested = round(min($remainingToPick, $allocationRemaining), 3);
                    $remainingToPick = max(0, round($remainingToPick - $suggested, 3));

                    fputcsv($output, [
                        $manifest->dispatch_number, $manifest->order?->order_number,
                        $manifest->order?->customer?->name, $manifest->order?->warehouse?->code,
                        $orderLine?->product?->sku, $orderLine?->product?->name,
                        $allocation->bin_code, $allocation->bin_barcode, $allocation->bin_type,
                        number_format((float) $line->quantity, 3, '.', ''),
                        number_format((float) $line->picked_quantity, 3, '.', ''),
                        number_format(max(0, (float) $line->quantity - (float) $line->picked_quantity), 3, '.', ''),
                        number_format((float) $allocation->reserved_quantity, 3, '.', ''),
                        number_format($pickedFromBin, 3, '.', ''),
                        number_format($allocationRemaining, 3, '.', ''),
                        number_format($suggested, 3, '.', ''),
                    ]);
                }
            }

            fclose($output);
        }, 'pick-list-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $manifest->dispatch_number) . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function scan(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'scan_code' => ['required', 'string', 'max:120'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'bin_barcode' => ['nullable', 'string', 'max:120'],
        ]);

        DB::transaction(function () use ($dispatch, $companyId, $branchId, $request, $data) {
            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->with('lines.orderLine.product')->lockForUpdate()->findOrFail($dispatch);
            abort_unless($manifest->status === 'prepared', 409, 'Picking scans are accepted only while the manifest is prepared.');

            $order = SalesOrder::where('company_id', $companyId)->findOrFail($manifest->sales_order_id);
            $configuredBins = DB::table('warehouse_bins')->where('company_id', $companyId)->where('warehouse_id', $order->warehouse_id)->where('is_active', true)->exists();
            $bin = null;
            if ($configuredBins) {
                if (empty($data['bin_barcode'])) throw ValidationException::withMessages(['bin_barcode' => 'Scan a warehouse bin barcode before confirming this pick.']);
                $bin = DB::table('warehouse_bins')->where('company_id', $companyId)->where('warehouse_id', $order->warehouse_id)
                    ->where('barcode', $data['bin_barcode'])->where('is_active', true)->whereIn('bin_type', ['pick', 'reserve'])->lockForUpdate()->first();
                if (!$bin) throw ValidationException::withMessages(['bin_barcode' => 'The scanned bin is unknown, inactive, or not a picking bin for this warehouse.']);
            }

            $matchedProductId = DB::table('product_barcodes')
                ->where('company_id', $companyId)->where('barcode', trim($data['scan_code']))
                ->value('product_id');
            if (!$matchedProductId) {
                $matchedProductId = DB::table('products')->where('company_id', $companyId)
                    ->where(function ($query) use ($data) {
                        $query->where('sku', trim($data['scan_code']))->orWhere('barcode', trim($data['scan_code']));
                    })->value('id');
            }
            $line = $matchedProductId ? $manifest->lines->first(function ($candidate) use ($matchedProductId) {
                return (int) $candidate->orderLine?->product_id === (int) $matchedProductId
                    && (float) $candidate->picked_quantity < (float) $candidate->quantity - 0.0005;
            }) : null;
            if (!$line) {
                throw ValidationException::withMessages(['scan_code' => 'This SKU / barcode is not on the manifest or its required quantity has already been picked.']);
            }

            $pendingVariance = DB::table('sales_dispatch_variances')->where('sales_dispatch_line_id', $line->id)
                ->where('status', 'pending')->exists();
            if ($pendingVariance) {
                throw ValidationException::withMessages(['variance' => 'Resolve the pending short-pick or damage report before recording more scans for this line.']);
            }

            $newPicked = round((float) $line->picked_quantity + (float) $data['quantity'], 3);
            if ($newPicked > (float) $line->quantity + 0.0005) {
                throw ValidationException::withMessages(['quantity' => 'Scanned quantity exceeds the manifest requirement.']);
            }

            if ($bin) {
                $binBalance = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)
                    ->where('warehouse_id', $order->warehouse_id)->where('warehouse_bin_id', $bin->id)
                    ->where('product_id', $line->orderLine->product_id)
                    ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
                if ((float) $data['quantity'] > $binBalance + 0.0005) throw ValidationException::withMessages(['quantity' => 'The selected bin does not contain enough of this SKU. Bin balance: '.$binBalance.'.']);

                $allocations = DB::table('sales_order_bin_allocations')->where('company_id', $companyId)
                    ->where('sales_order_id', $order->id)->where('sales_order_line_id', $line->orderLine->id)
                    ->where('status', 'reserved')->orderBy('id')->lockForUpdate()->get();
                if ($allocations->isNotEmpty()) {
                    $allocation = $allocations->firstWhere('warehouse_bin_id', $bin->id);
                    $allocatedAvailable = $allocation
                        ? max(0, (float) $allocation->reserved_quantity - (float) $allocation->picked_quantity)
                        : 0;
                    if ((float) $data['quantity'] > $allocatedAvailable + 0.0005) {
                        throw ValidationException::withMessages(['bin_barcode' => 'This bin is not allocated to the order line, or its remaining allocation is insufficient.']);
                    }
                    DB::table('sales_order_bin_allocations')->where('id', $allocation->id)->update([
                        'picked_quantity' => round((float) $allocation->picked_quantity + (float) $data['quantity'], 3),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $order->warehouse_id, 'warehouse_bin_id' => $bin->id,
                    'product_id' => $line->orderLine->product_id, 'movement_type' => 'pick',
                    'quantity' => round((float) $data['quantity'], 3), 'reference_type' => 'sales_dispatch',
                    'reference_id' => $manifest->id, 'created_by' => $request->user()->id,
                    'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('sales_dispatch_pick_scans')->insert([
                'sales_dispatch_id' => $manifest->id,
                'sales_dispatch_line_id' => $line->id,
                'product_id' => $line->orderLine->product_id,
                'warehouse_bin_id' => $bin?->id,
                'scan_code' => $data['scan_code'],
                'quantity' => round((float) $data['quantity'], 3),
                'scanned_by' => $request->user()->id,
                'scanned_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $line->update(['picked_quantity' => $newPicked]);
        });

        return back()->with('status', 'Warehouse pick scan recorded.');
    }


    public function reportVariance(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'sales_dispatch_line_id' => ['required', 'integer'],
            'variance_type' => ['required', Rule::in(['short_pick', 'damaged'])],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'source_bin_barcode' => ['nullable', 'string', 'max:120'],
            'quarantine_bin_barcode' => ['nullable', 'string', 'max:120'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($dispatch, $companyId, $branchId, $request, $data) {
            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($dispatch);
            abort_unless($manifest->status === 'prepared', 409, 'Discrepancies can only be reported on prepared manifests.');

            $line = DB::table('sales_dispatch_lines')->where('sales_dispatch_id', $manifest->id)
                ->where('id', $data['sales_dispatch_line_id'])->lockForUpdate()->first();
            abort_unless($line, 404);
            $order = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($manifest->sales_order_id);

            $parallelPrepared = DB::table('sales_dispatch_lines as other_lines')
                ->join('sales_dispatches as other_dispatches', 'other_dispatches.id', '=', 'other_lines.sales_dispatch_id')
                ->where('other_dispatches.sales_order_id', $order->id)
                ->where('other_lines.sales_order_line_id', $line->sales_order_line_id)
                ->where('other_dispatches.status', 'prepared')
                ->where('other_dispatches.id', '!=', $manifest->id)
                ->exists();
            if ($parallelPrepared) {
                throw ValidationException::withMessages(['variance' => 'Resolve the other prepared manifest for this order line before reporting a discrepancy.']);
            }

            $quantity = round((float) $data['quantity'], 3);
            $pendingForLine = (float) DB::table('sales_dispatch_variances')
                ->where('sales_dispatch_line_id', $line->id)->where('status', 'pending')->sum('quantity');
            $unpicked = round((float) $line->quantity - (float) $line->picked_quantity, 3);
            if ($quantity + $pendingForLine > $unpicked + 0.0005) {
                throw ValidationException::withMessages(['quantity' => 'Discrepancy quantity exceeds the unpicked manifest quantity after other pending reports.']);
            }

            $configuredBins = DB::table('warehouse_bins')->where('company_id', $companyId)
                ->where('warehouse_id', $order->warehouse_id)->where('is_active', true)->exists();
            $sourceBin = null;
            $quarantineBin = null;
            if ($configuredBins) {
                if (empty($data['source_bin_barcode'])) {
                    throw ValidationException::withMessages(['source_bin_barcode' => 'Scan the allocated source-bin barcode for this discrepancy.']);
                }
                $sourceBin = DB::table('warehouse_bins')->where('company_id', $companyId)
                    ->where('warehouse_id', $order->warehouse_id)->where('barcode', trim($data['source_bin_barcode']))
                    ->where('is_active', true)->whereIn('bin_type', ['pick', 'reserve'])->lockForUpdate()->first();
                if (!$sourceBin) {
                    throw ValidationException::withMessages(['source_bin_barcode' => 'The source bin must be active, sellable, and in this dispatch warehouse.']);
                }

                $allocation = DB::table('sales_order_bin_allocations')->where('company_id', $companyId)
                    ->where('sales_order_id', $order->id)->where('sales_order_line_id', $line->sales_order_line_id)
                    ->where('warehouse_bin_id', $sourceBin->id)->where('status', 'reserved')->lockForUpdate()->first();
                if (!$allocation) {
                    throw ValidationException::withMessages(['source_bin_barcode' => 'This bin is not allocated to the sales order line.']);
                }
                $pendingForBin = (float) DB::table('sales_dispatch_variances')
                    ->where('sales_order_line_id', $line->sales_order_line_id)
                    ->where('source_bin_id', $sourceBin->id)->where('status', 'pending')->sum('quantity');
                $allocationAvailable = max(0, (float) $allocation->reserved_quantity - (float) $allocation->picked_quantity - $pendingForBin);
                if ($quantity > $allocationAvailable + 0.0005) {
                    throw ValidationException::withMessages(['quantity' => 'Discrepancy exceeds the unpicked allocation remaining in this bin.']);
                }

                if ($data['variance_type'] === 'damaged') {
                    if (empty($data['quarantine_bin_barcode'])) {
                        throw ValidationException::withMessages(['quarantine_bin_barcode' => 'A quarantine-bin barcode is required for damaged stock.']);
                    }
                    $quarantineBin = DB::table('warehouse_bins')->where('company_id', $companyId)
                        ->where('warehouse_id', $order->warehouse_id)->where('barcode', trim($data['quarantine_bin_barcode']))
                        ->where('is_active', true)->where('bin_type', 'quarantine')->lockForUpdate()->first();
                    if (!$quarantineBin) {
                        throw ValidationException::withMessages(['quarantine_bin_barcode' => 'Choose an active quarantine bin in this dispatch warehouse.']);
                    }
                }
            } elseif ($data['variance_type'] === 'damaged') {
                throw ValidationException::withMessages(['quarantine_bin_barcode' => 'Damaged-stock reconciliation requires configured warehouse pick and quarantine bins.']);
            }

            $now = now();
            DB::table('sales_dispatch_variances')->insert([
                'company_id' => $companyId,
                'branch_id' => $manifest->branch_id,
                'sales_dispatch_id' => $manifest->id,
                'sales_dispatch_line_id' => $line->id,
                'sales_order_line_id' => $line->sales_order_line_id,
                'source_bin_id' => $sourceBin->id ?? null,
                'quarantine_bin_id' => $quarantineBin->id ?? null,
                'variance_type' => $data['variance_type'],
                'quantity' => $quantity,
                'original_line_quantity' => round((float) $line->quantity, 3),
                'reason' => $data['reason'],
                'status' => 'pending',
                'reported_by' => $request->user()->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return back()->with('status', 'Dispatch discrepancy recorded. The manifest line remains unchanged until an independent reviewer approves or rejects it.');
    }

    public function approveVariance(Request $request, int $variance)
    {
        return $this->resolveVariance($request, $variance, 'approved');
    }

    public function rejectVariance(Request $request, int $variance)
    {
        return $this->resolveVariance($request, $variance, 'rejected');
    }

    private function resolveVariance(Request $request, int $variance, string $decision)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.adjust.approve');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'review_notes' => ['required', 'string', 'max:1000'],
            'credit_note_id' => ['nullable', 'integer'],
        ]);

        DB::transaction(function () use ($request, $variance, $decision, $companyId, $branchId, $data) {
            $record = DB::table('sales_dispatch_variances')->where('company_id', $companyId)
                ->where('id', $variance)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending', 409, 'This dispatch discrepancy has already been resolved.');
            abort_if((int) $record->reported_by === (int) $request->user()->id, 403, 'The discrepancy reporter cannot approve or reject their own report.');

            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($record->sales_dispatch_id);
            abort_unless($manifest->status === 'prepared', 409, 'Only prepared manifests can have discrepancies reviewed.');

            if ($decision === 'rejected') {
                DB::table('sales_dispatch_variances')->where('id', $record->id)->update([
                    'status' => 'rejected', 'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(), 'review_notes' => $data['review_notes'], 'updated_at' => now(),
                ]);
                return;
            }

            $line = DB::table('sales_dispatch_lines')->where('sales_dispatch_id', $manifest->id)
                ->where('id', $record->sales_dispatch_line_id)->lockForUpdate()->first();
            abort_unless($line, 404);
            $quantity = round((float) $record->quantity, 3);
            $otherPending = (float) DB::table('sales_dispatch_variances')
                ->where('sales_dispatch_line_id', $line->id)->where('status', 'pending')
                ->where('id', '!=', $record->id)->sum('quantity');
            $revisedQuantity = round((float) $line->quantity - $quantity, 3);
            if ($revisedQuantity < (float) $line->picked_quantity - 0.0005
                || $revisedQuantity - (float) $line->picked_quantity < $otherPending - 0.0005) {
                throw ValidationException::withMessages(['variance' => 'Approval would reduce the manifest below quantities already picked or other pending discrepancies.']);
            }

            $order = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($manifest->sales_order_id);
            $orderLine = DB::table('sales_order_lines')->where('id', $record->sales_order_line_id)->lockForUpdate()->first();
            abort_unless($orderLine, 404);
            $product = DB::table('products')->where('company_id', $companyId)->where('id', $orderLine->product_id)->lockForUpdate()->first();
            abort_unless($product, 404);

            $invoice = DB::table('customer_invoices')->where('company_id', $companyId)
                ->where('sales_order_id', $order->id)->lockForUpdate()->first();
            abort_unless($invoice, 409, 'The fulfilled sales order has no linked customer invoice; reconcile the finance document before approving this variance.');
            $invoiceLine = DB::table('customer_invoice_lines')->where('customer_invoice_id', $invoice->id)
                ->where('sales_order_line_id', $record->sales_order_line_id)->lockForUpdate()->first();
            if (!$invoiceLine) {
                $legacyCandidates = DB::table('customer_invoice_lines')->where('customer_invoice_id', $invoice->id)
                    ->where('product_id', $orderLine->product_id)->lockForUpdate()->get();
                if ($legacyCandidates->count() !== 1) {
                    throw ValidationException::withMessages(['variance' => 'The invoice line cannot be matched unambiguously to this sales-order line. Finance must reconcile the invoice before approval.']);
                }
                $invoiceLine = $legacyCandidates->first();
            }

            $creditNoteId = null;
            if ($invoice->status === 'draft') {
                $revisedInvoiceQuantity = round((float) $invoiceLine->quantity - $quantity, 3);
                if ($revisedInvoiceQuantity < -0.0005) {
                    throw ValidationException::withMessages(['variance' => 'The discrepancy exceeds the quantity on the draft invoice line. Reconcile the invoice before approval.']);
                }
                $revisedNet = round(max(0, $revisedInvoiceQuantity) * (float) $invoiceLine->unit_price, 2);
                $revisedGst = round($revisedNet * (float) $invoiceLine->gst_rate / 100, 2);
                DB::table('customer_invoice_lines')->where('id', $invoiceLine->id)->update([
                    'quantity' => max(0, $revisedInvoiceQuantity),
                    'net_amount' => $revisedNet,
                    'gst_amount' => $revisedGst,
                    'total_amount' => round($revisedNet + $revisedGst, 2),
                    'updated_at' => now(),
                ]);
                $invoiceTotals = DB::table('customer_invoice_lines')->where('customer_invoice_id', $invoice->id)
                    ->selectRaw('COALESCE(SUM(net_amount),0) AS net_amount, COALESCE(SUM(gst_amount),0) AS gst_amount, COALESCE(SUM(total_amount),0) AS total_amount')
                    ->first();
                DB::table('customer_invoices')->where('id', $invoice->id)->update([
                    'net_amount' => $invoiceTotals->net_amount,
                    'gst_amount' => $invoiceTotals->gst_amount,
                    'amount' => $invoiceTotals->total_amount,
                    'updated_at' => now(),
                ]);
            } elseif ($invoice->status === 'posted') {
                $creditNoteId = (int) ($data['credit_note_id'] ?? 0);
                $creditNote = $creditNoteId
                    ? DB::table('customer_credit_notes')->where('company_id', $companyId)
                        ->where('customer_invoice_id', $invoice->id)->where('id', $creditNoteId)
                        ->where('status', 'posted')->lockForUpdate()->first()
                    : null;
                if (!$creditNote) {
                    throw ValidationException::withMessages(['credit_note_id' => 'This invoice is already posted. Link a posted customer credit note for the undelivered quantity before approving the dispatch variance.']);
                }
                $linkedVariances = DB::table('sales_dispatch_variances as v')
                    ->join('customer_invoice_lines as il', 'il.sales_order_line_id', '=', 'v.sales_order_line_id')
                    ->where('v.customer_credit_note_id', $creditNoteId)->where('v.status', 'approved')
                    ->select('v.quantity', 'il.unit_price', 'il.gst_rate')->get();
                $requiredCredit = 0.0;
                foreach ($linkedVariances as $linked) {
                    $linkedNet = round((float) $linked->quantity * (float) $linked->unit_price, 2);
                    $requiredCredit += round($linkedNet + round($linkedNet * (float) $linked->gst_rate / 100, 2), 2);
                }
                $currentNet = round($quantity * (float) $invoiceLine->unit_price, 2);
                $requiredCredit += round($currentNet + round($currentNet * (float) $invoiceLine->gst_rate / 100, 2), 2);
                if ($requiredCredit > (float) $creditNote->amount + 0.009) {
                    throw ValidationException::withMessages(['credit_note_id' => 'The posted credit note amount does not cover all dispatch variances linked to it.']);
                }
            } else {
                throw ValidationException::withMessages(['variance' => 'The linked invoice is not in a state that permits dispatch variance approval.']);
            }

            $sourceBin = null;
            $quarantineBin = null;
            $allocation = null;
            if ($record->source_bin_id) {
                $sourceBin = DB::table('warehouse_bins')->where('company_id', $companyId)
                    ->where('warehouse_id', $order->warehouse_id)->where('id', $record->source_bin_id)
                    ->where('is_active', true)->lockForUpdate()->first();
                abort_unless($sourceBin && $sourceBin->bin_type !== 'quarantine', 409, 'The original discrepancy bin is no longer an active sellable bin.');

                $allocation = DB::table('sales_order_bin_allocations')->where('company_id', $companyId)
                    ->where('sales_order_id', $order->id)->where('sales_order_line_id', $line->sales_order_line_id)
                    ->where('warehouse_bin_id', $sourceBin->id)->where('status', 'reserved')->lockForUpdate()->first();
                abort_unless($allocation, 409, 'The sales order bin allocation no longer exists.');
                $pendingOnBin = (float) DB::table('sales_dispatch_variances')
                    ->where('sales_order_line_id', $line->sales_order_line_id)
                    ->where('source_bin_id', $sourceBin->id)->where('status', 'pending')
                    ->where('id', '!=', $record->id)->sum('quantity');
                $allocationAvailable = (float) $allocation->reserved_quantity - (float) $allocation->picked_quantity;
                if ($quantity + $pendingOnBin > $allocationAvailable + 0.0005) {
                    throw ValidationException::withMessages(['variance' => 'The bin allocation changed after the discrepancy was reported. Reconcile the allocation before approval.']);
                }

                $sourceBalance = (float) DB::table('stock_bin_movements')->where('company_id', $companyId)
                    ->where('warehouse_id', $order->warehouse_id)->where('warehouse_bin_id', $sourceBin->id)
                    ->where('product_id', $orderLine->product_id)
                    ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in','quarantine_in','quarantine_release_in','cycle_count_in','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out','quarantine_out','quarantine_release_out','quarantine_dispose','cycle_count_out') THEN -quantity ELSE 0 END),0) AS balance")
                    ->value('balance');
                if ($quantity > $sourceBalance + 0.0005) {
                    throw ValidationException::withMessages(['variance' => 'The source bin no longer contains the reported quantity. Recount the bin before approval.']);
                }
            }

            $now = now();
            $quarantineCaseId = null;
            if ($record->variance_type === 'short_pick') {
                $onHand = InventoryLedger::onHand($companyId, (int) $order->warehouse_id, (int) $orderLine->product_id);
                if ($quantity > $onHand + 0.0005) {
                    throw ValidationException::withMessages(['variance' => 'Warehouse on-hand is below the short-pick quantity. Reconcile stock before approval.']);
                }
                $unitCost = (float) (DB::table('inventory_cost_balances')->where('company_id', $companyId)
                    ->where('warehouse_id', $order->warehouse_id)->where('product_id', $orderLine->product_id)
                    ->value('average_unit_cost') ?? $product->standard_cost);
                InventoryLedger::record(
                    $companyId, (int) $order->warehouse_id, (int) $orderLine->product_id,
                    'adjustment_out', $quantity, $unitCost, (int) $request->user()->id,
                    'dispatch_short_pick', (int) $record->id, $data['review_notes']
                );
                if ($sourceBin) {
                    DB::table('stock_bin_movements')->insert([
                        'company_id' => $companyId, 'warehouse_id' => $order->warehouse_id,
                        'warehouse_bin_id' => $sourceBin->id, 'product_id' => $orderLine->product_id,
                        'movement_type' => 'cycle_count_out', 'quantity' => $quantity,
                        'reference_type' => 'dispatch_variance', 'reference_id' => $record->id,
                        'created_by' => $request->user()->id, 'occurred_at' => $now,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            } else {
                abort_unless($sourceBin && $record->quarantine_bin_id, 409, 'Damaged stock must have both its original bin and a quarantine destination.');
                $quarantineBin = DB::table('warehouse_bins')->where('company_id', $companyId)
                    ->where('warehouse_id', $order->warehouse_id)->where('id', $record->quarantine_bin_id)
                    ->where('is_active', true)->where('bin_type', 'quarantine')->lockForUpdate()->first();
                abort_unless($quarantineBin, 409, 'The quarantine destination is no longer active.');

                $quarantineCaseId = DB::table('stock_quarantine_cases')->insertGetId([
                    'company_id' => $companyId, 'warehouse_id' => $order->warehouse_id,
                    'product_id' => $orderLine->product_id, 'source_bin_id' => $sourceBin->id,
                    'quarantine_bin_id' => $quarantineBin->id,
                    'case_number' => 'Q-' . now()->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                    'quantity' => $quantity,
                    'reason' => 'Dispatch damage on '.$manifest->dispatch_number.': '.$record->reason,
                    'status' => 'open', 'created_by' => $request->user()->id,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ([[$sourceBin, 'quarantine_out'], [$quarantineBin, 'quarantine_in']] as [$bin, $type]) {
                    DB::table('stock_bin_movements')->insert([
                        'company_id' => $companyId, 'warehouse_id' => $order->warehouse_id,
                        'warehouse_bin_id' => $bin->id, 'product_id' => $orderLine->product_id,
                        'movement_type' => $type, 'quantity' => $quantity,
                        'reference_type' => 'quarantine_case', 'reference_id' => $quarantineCaseId,
                        'created_by' => $request->user()->id, 'occurred_at' => $now,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            DB::table('sales_dispatch_lines')->where('id', $line->id)->update([
                'quantity' => $revisedQuantity, 'updated_at' => $now,
            ]);
            DB::table('sales_dispatch_variances')->where('id', $record->id)->update([
                'status' => 'approved', 'revised_line_quantity' => $revisedQuantity,
                'reviewed_by' => $request->user()->id, 'reviewed_at' => $now,
                'review_notes' => $data['review_notes'], 'stock_quarantine_case_id' => $quarantineCaseId,
                'customer_credit_note_id' => $creditNoteId,
                'updated_at' => $now,
            ]);
        });

        return back()->with('status', $decision === 'approved'
            ? 'Dispatch discrepancy approved. The dispatch quantity now reflects shippable stock; the unshipped sales-order balance remains open.'
            : 'Dispatch discrepancy rejected. The manifest and stock balances were not changed.');
    }

    public function dispatch(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($dispatch, $companyId, $branchId, $request) {
            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->with('lines.orderLine.product')->lockForUpdate()->findOrFail($dispatch);
            abort_unless($manifest->status === 'prepared', 409, 'Only prepared manifests can be dispatched.');
            abort_if($manifest->lines->isEmpty(), 422, 'A dispatch manifest must contain at least one line.');
            if (DB::table('sales_dispatch_variances')->where('sales_dispatch_id', $manifest->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['variance' => 'Review every pending dispatch discrepancy before dispatching this manifest.']);
            }

            $order = SalesOrder::where('company_id', $companyId)
                ->lockForUpdate()->findOrFail($manifest->sales_order_id);
            $dispatchTotals = [];
            foreach ($manifest->lines as $line) {
                if ((float) $line->picked_quantity + 0.0005 < (float) $line->quantity) {
                    throw ValidationException::withMessages([
                        'picking' => 'Complete the required SKU scans before dispatching '.$line->orderLine?->product?->name.'.',
                    ]);
                }
                $productId = (int) $line->orderLine->product_id;
                $dispatchTotals[$productId] = ($dispatchTotals[$productId] ?? 0) + (float) $line->quantity;
            }
            foreach ($dispatchTotals as $productId => $requiredQuantity) {
                $onHand = InventoryLedger::onHand($companyId, (int) $order->warehouse_id, (int) $productId);
                if ($requiredQuantity > $onHand + 0.0005) {
                    throw ValidationException::withMessages([
                        'stock' => 'Insufficient physical stock to dispatch '.$manifest->lines->first(fn ($line) => (int) $line->orderLine->product_id === (int) $productId)?->orderLine?->product?->name.'.',
                    ]);
                }
            }

            foreach ($manifest->lines as $line) {
                InventoryLedger::record(
                    $companyId,
                    (int) $order->warehouse_id,
                    (int) $line->orderLine->product_id,
                    'issue',
                    (float) $line->quantity,
                    0,
                    $request->user()->id,
                    'sales_dispatch',
                    $manifest->id,
                    'Dispatch '.$manifest->dispatch_number.' for sales order '.$order->order_number
                );
            }

            $pickedBins = DB::table('sales_dispatch_pick_scans')
                ->where('sales_dispatch_id', $manifest->id)->whereNotNull('warehouse_bin_id')
                ->selectRaw('warehouse_bin_id, product_id, SUM(quantity) AS quantity')
                ->groupBy('warehouse_bin_id', 'product_id')->get();
            foreach ($pickedBins as $pickedBin) {
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $order->warehouse_id,
                    'warehouse_bin_id' => $pickedBin->warehouse_bin_id, 'product_id' => $pickedBin->product_id,
                    'movement_type' => 'dispatch_complete', 'quantity' => $pickedBin->quantity,
                    'reference_type' => 'sales_dispatch', 'reference_id' => $manifest->id,
                    'created_by' => $request->user()->id, 'occurred_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $this->reconcileInvoiceForDispatch($manifest, $order, (int) $request->user()->id);

            $manifest->update([
                'status' => 'dispatched',
                'dispatched_by' => $request->user()->id,
                'dispatched_at' => now(),
            ]);
        });

        return back()->with('status', 'Picked quantities dispatched and issued from inventory. The manifest is now awaiting proof of delivery.');
    }

    private function reconcileInvoiceForDispatch(SalesDispatch $manifest, SalesOrder $order, int $userId): void
    {
        abort_unless($order->customer_invoice_id, 409, 'The sales order has no customer invoice to reconcile.');
        $invoice = CustomerInvoice::where('company_id', $order->company_id)
            ->lockForUpdate()->findOrFail($order->customer_invoice_id);
        abort_unless(in_array($invoice->status, ['draft', 'posted'], true), 409, 'The sales-order invoice must be draft or posted before dispatch reconciliation.');

        if ($invoice->status === 'draft') {
            $shipped = DB::table('sales_dispatch_lines as lines')
                ->join('sales_dispatches as dispatches', 'dispatches.id', '=', 'lines.sales_dispatch_id')
                ->where('dispatches.sales_order_id', $order->id)
                ->whereIn('dispatches.status', ['dispatched', 'delivered'])
                ->select('lines.sales_order_line_id')
                ->selectRaw('SUM(lines.quantity) AS shipped_quantity')
                ->groupBy('lines.sales_order_line_id')
                ->pluck('shipped_quantity', 'sales_order_line_id')
                ->map(fn ($quantity) => (float) $quantity)
                ->all();

            foreach ($manifest->lines as $dispatchLine) {
                $lineId = (int) $dispatchLine->sales_order_line_id;
                $shipped[$lineId] = round(($shipped[$lineId] ?? 0) + (float) $dispatchLine->quantity, 3);
            }

            $now = now();
            foreach ($order->lines as $orderLine) {
                $quantity = round((float) ($shipped[$orderLine->id] ?? 0), 3);
                $net = round($quantity * (float) $orderLine->unit_price, 2);
                $gstRate = (float) $orderLine->gst_rate;
                $gst = round($net * $gstRate / 100, 2);
                $values = [
                    'product_id' => $orderLine->product_id,
                    'description' => $orderLine->product?->name ?? 'Sales item',
                    'quantity' => $quantity,
                    'unit_price' => $orderLine->unit_price,
                    'net_amount' => $net,
                    'gst_rate' => $gstRate,
                    'gst_amount' => $gst,
                    'total_amount' => round($net + $gst, 2),
                    'updated_at' => $now,
                ];
                $invoiceLine = DB::table('customer_invoice_lines')
                    ->where('customer_invoice_id', $invoice->id)
                    ->where('sales_order_line_id', $orderLine->id)->first();
                if ($invoiceLine) {
                    DB::table('customer_invoice_lines')->where('id', $invoiceLine->id)->update($values);
                } else {
                    $values['customer_invoice_id'] = $invoice->id;
                    $values['sales_order_line_id'] = $orderLine->id;
                    $values['created_at'] = $now;
                    DB::table('customer_invoice_lines')->insert($values);
                }
            }

            $totals = DB::table('customer_invoice_lines')->where('customer_invoice_id', $invoice->id)
                ->selectRaw('COALESCE(SUM(net_amount), 0) AS net_amount')
                ->selectRaw('COALESCE(SUM(gst_amount), 0) AS gst_amount')
                ->selectRaw('COALESCE(SUM(total_amount), 0) AS total_amount')
                ->first();
            $invoice->update([
                'net_amount' => round((float) $totals->net_amount, 2),
                'gst_amount' => round((float) $totals->gst_amount, 2),
                'amount' => round((float) $totals->total_amount, 2),
            ]);

            return;
        }

        if (DB::table('customer_debit_notes')->where('sales_dispatch_id', $manifest->id)->exists()) {
            return;
        }
        abort_unless($invoice->currency === 'PGK', 422, 'Automatic dispatch debit notes currently support PGK invoices only.');

        $net = 0.0;
        $gst = 0.0;
        foreach ($manifest->lines as $dispatchLine) {
            $orderLine = $order->lines->firstWhere('id', (int) $dispatchLine->sales_order_line_id);
            abort_unless($orderLine, 409, 'A dispatched line no longer belongs to its sales order.');
            $lineNet = round((float) $dispatchLine->quantity * (float) $orderLine->unit_price, 2);
            $lineRate = (float) $orderLine->gst_rate;
            abort_unless(abs($lineRate - (float) ($invoice->gst_rate ?? 0)) < 0.01, 422, 'The dispatch tax rate does not match its posted invoice; reconcile mixed tax rates before issuing a debit note.');
            $net += $lineNet;
            $gst += round($lineNet * $lineRate / 100, 2);
        }
        $net = round($net, 2);
        $gst = round($gst, 2);
        $gross = round($net + $gst, 2);
        abort_if($gross <= 0, 422, 'A dispatch debit note must have a positive value.');

        $now = now();
        DB::table('customer_debit_notes')->insert([
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'customer_id' => $order->customer_id,
            'customer_invoice_id' => $invoice->id,
            'sales_dispatch_id' => $manifest->id,
            'debit_note_number' => 'DN-SHIP-' . $manifest->id,
            'debit_note_date' => $now->toDateString(),
            'description' => 'Additional dispatch ' . $manifest->dispatch_number . ' for sales order ' . $order->order_number,
            'amount' => $gross,
            'net_amount' => $net,
            'gst_amount' => $gst,
            'gst_rate' => (float) ($invoice->gst_rate ?? 0),
            'gst_treatment' => $invoice->gst_treatment ?? 'out_of_scope',
            'currency' => 'PGK',
            'status' => 'draft',
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function cancel(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'cancellation_reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($dispatch, $companyId, $branchId, $request, $data) {
            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->with('lines')->lockForUpdate()->findOrFail($dispatch);
            abort_unless($manifest->status === 'prepared', 409, 'Only prepared dispatch manifests can be cancelled. Dispatched stock must be handled through the sales return workflow.');
            if (DB::table('sales_dispatch_variances')->where('sales_dispatch_id', $manifest->id)->where('status', 'approved')->exists()) {
                abort(409, 'A manifest with an approved short-pick or damage variance cannot be cancelled. Dispatch its revised shippable quantity or reconcile it through an authorised inventory workflow.');
            }

            $order = SalesOrder::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($manifest->sales_order_id);
            $scans = DB::table('sales_dispatch_pick_scans as scans')
                ->join('sales_dispatch_lines as dispatch_lines', 'dispatch_lines.id', '=', 'scans.sales_dispatch_line_id')
                ->where('scans.sales_dispatch_id', $manifest->id)
                ->select('scans.*', 'dispatch_lines.sales_order_line_id')
                ->orderBy('scans.id')->lockForUpdate()->get();
            $now = now();

            foreach ($scans->whereNotNull('warehouse_bin_id')->groupBy(fn ($scan) => $scan->warehouse_bin_id.'|'.$scan->product_id) as $group) {
                $scan = $group->first();
                $quantity = round((float) $group->sum('quantity'), 3);
                if ($quantity <= 0) continue;
                DB::table('stock_bin_movements')->insert([
                    'company_id' => $companyId, 'warehouse_id' => $order->warehouse_id,
                    'warehouse_bin_id' => $scan->warehouse_bin_id, 'product_id' => $scan->product_id,
                    'movement_type' => 'pick_return', 'quantity' => $quantity,
                    'reference_type' => 'sales_dispatch_cancel', 'reference_id' => $manifest->id,
                    'created_by' => $request->user()->id, 'occurred_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            foreach ($scans->whereNotNull('warehouse_bin_id')->groupBy(fn ($scan) => $scan->sales_order_line_id.'|'.$scan->warehouse_bin_id) as $group) {
                $scan = $group->first();
                $quantity = round((float) $group->sum('quantity'), 3);
                $allocation = DB::table('sales_order_bin_allocations')->where('company_id', $companyId)
                    ->where('sales_order_id', $order->id)->where('sales_order_line_id', $scan->sales_order_line_id)
                    ->where('warehouse_bin_id', $scan->warehouse_bin_id)->where('status', 'reserved')
                    ->lockForUpdate()->first();
                if ($allocation) {
                    if ($quantity > (float) $allocation->picked_quantity + 0.0005) {
                        abort(409, 'The pick allocation history does not match the manifest scans; reconcile before cancelling.');
                    }
                    DB::table('sales_order_bin_allocations')->where('id', $allocation->id)->update([
                        'picked_quantity' => round(max(0, (float) $allocation->picked_quantity - $quantity), 3),
                        'updated_at' => $now,
                    ]);
                }
            }

            DB::table('sales_dispatch_variances')->where('sales_dispatch_id', $manifest->id)
                ->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => $now]);

            DB::table('sales_dispatch_lines')->where('sales_dispatch_id', $manifest->id)->update([
                'picked_quantity' => 0, 'updated_at' => $now,
            ]);
            $manifest->update([
                'status' => 'cancelled', 'cancelled_by' => $request->user()->id,
                'cancelled_at' => $now, 'cancellation_reason' => $data['cancellation_reason'],
            ]);
        });

        return back()->with('status', 'Prepared dispatch cancelled. Scanned quantities were returned to their original bins and order allocations restored.');
    }

    public function pod(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'received_by' => ['required', 'string', 'max:160'],
            'pod_reference' => ['nullable', 'string', 'max:255'],
            'pod_notes' => ['nullable', 'string', 'max:2000'],
            'delivered_at' => ['nullable', 'date'],
            'signature_image' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:5120'],
            'pod_files' => ['nullable', 'array', 'max:5'],
            'pod_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        DB::transaction(function () use ($dispatch, $companyId, $branchId, $request, $data) {
            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($dispatch);
            abort_unless($manifest->status === 'dispatched', 409, 'Proof of delivery can only be recorded for a dispatched manifest.');
            $activeRunStop = DB::table('sales_delivery_run_stops as stops')
                ->join('sales_delivery_runs as runs', 'runs.id', '=', 'stops.sales_delivery_run_id')
                ->where('stops.sales_dispatch_id', $manifest->id)
                ->where('runs.status', 'in_progress')->lockForUpdate()
                ->first(['stops.id', 'stops.status']);
            if ($activeRunStop && $activeRunStop->status !== 'arrived') {
                throw ValidationException::withMessages(['pod' => 'Record arrival at this delivery stop before submitting proof of delivery.']);
            }
            $manifest->update([
                'status' => 'delivered', 'received_by' => $data['received_by'],
                'pod_reference' => $data['pod_reference'] ?? null,
                'pod_notes' => $data['pod_notes'] ?? null,
                'pod_recorded_by' => $request->user()->id,
                'delivered_at' => $data['delivered_at'] ?? now(),
            ]);
            $deliveredAt = $data['delivered_at'] ?? now();
            DB::table('sales_delivery_run_stops')->where('sales_dispatch_id', $manifest->id)
                ->whereIn('status', ['pending', 'arrived'])
                ->whereIn('sales_delivery_run_id', DB::table('sales_delivery_runs')->select('id')->where('status', 'in_progress'))
                ->update([
                    'status' => 'delivered', 'delivery_outcome' => 'delivered',
                    'departed_at' => $deliveredAt, 'resolved_at' => $deliveredAt,
                    'resolved_by' => $request->user()->id, 'updated_at' => now(),
                ]);

            if ($request->hasFile('signature_image')) {
                $file = $request->file('signature_image');
                $path = $file->store("sales-dispatch-pod/{$companyId}/{$manifest->id}", 'local');
                DB::table('sales_dispatch_pod_attachments')->insert([
                    'company_id' => $companyId, 'sales_dispatch_id' => $manifest->id,
                    'evidence_type' => 'signature', 'original_filename' => $file->getClientOriginalName(),
                    'storage_path' => $path, 'mime_type' => $file->getMimeType(), 'file_size' => $file->getSize(),
                    'uploaded_by' => $request->user()->id, 'uploaded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ($request->file('pod_files', []) as $file) {
                $path = $file->store("sales-dispatch-pod/{$companyId}/{$manifest->id}", 'local');
                DB::table('sales_dispatch_pod_attachments')->insert([
                    'company_id' => $companyId, 'sales_dispatch_id' => $manifest->id,
                    'evidence_type' => 'document', 'original_filename' => $file->getClientOriginalName(),
                    'storage_path' => $path, 'mime_type' => $file->getMimeType(), 'file_size' => $file->getSize(),
                    'uploaded_by' => $request->user()->id, 'uploaded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return back()->with('status', 'Proof of delivery and any uploaded signature / delivery evidence recorded securely.');
    }

    public function downloadPodAttachment(Request $request, int $dispatch, int $attachment)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $manifest = SalesDispatch::where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->findOrFail($dispatch);
        $evidence = DB::table('sales_dispatch_pod_attachments')
            ->where('company_id', $companyId)->where('sales_dispatch_id', $manifest->id)
            ->where('id', $attachment)->first();
        abort_unless($evidence && Storage::disk('local')->exists($evidence->storage_path), 404, 'POD evidence was not found.');
        $filename = basename($evidence->original_filename);
        return Storage::disk('local')->download($evidence->storage_path, $filename, ['Content-Type' => $evidence->mime_type]);
    }
}
