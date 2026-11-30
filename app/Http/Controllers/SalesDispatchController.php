<?php

namespace App\Http\Controllers;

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

            $manifest->update([
                'status' => 'dispatched',
                'dispatched_by' => $request->user()->id,
                'dispatched_at' => now(),
            ]);
        });

        return back()->with('status', 'Picked quantities dispatched and issued from inventory. The manifest is now awaiting proof of delivery.');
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
            $manifest->update([
                'status' => 'delivered', 'received_by' => $data['received_by'],
                'pod_reference' => $data['pod_reference'] ?? null,
                'pod_notes' => $data['pod_notes'] ?? null,
                'pod_recorded_by' => $request->user()->id,
                'delivered_at' => $data['delivered_at'] ?? now(),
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
