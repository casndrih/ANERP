<?php

namespace App\Http\Controllers;

use App\Models\SalesDispatch;
use App\Models\SalesOrder;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    public function dispatch(Request $request, int $dispatch)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($dispatch, $companyId, $branchId, $request) {
            $manifest = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($dispatch);
            abort_unless($manifest->status === 'prepared', 409, 'Only prepared manifests can be dispatched.');
            $manifest->update(['status' => 'dispatched', 'dispatched_by' => $request->user()->id, 'dispatched_at' => now()]);
        });

        return back()->with('status', 'Dispatch recorded. The manifest is now awaiting proof of delivery.');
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
        });

        return back()->with('status', 'Proof of delivery recorded.');
    }
}
