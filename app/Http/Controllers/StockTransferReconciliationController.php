<?php

namespace App\\Http\\Controllers;

use App\\Models\\StockTransfer;
use App\\Support\\CompanyAuthorizer;
use Illuminate\\Http\\Request;
use Illuminate\\Validation\\Rule;

class StockTransferReconciliationController extends Controller
{
    private function transfers(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', Rule::in(['pending_dispatch', 'in_transit', 'received', 'received_with_discrepancy'])],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        return StockTransfer::query()
            ->where('company_id', $companyId)
            ->when($branchId, fn ($query) => $query
                ->whereHas('fromWarehouse', fn ($warehouse) => $warehouse->where('branch_id', $branchId))
                ->whereHas('toWarehouse', fn ($warehouse) => $warehouse->where('branch_id', $branchId)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['from_date'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['to_date'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->with(['fromWarehouse', 'toWarehouse', 'product', 'creator', 'dispatcher', 'receiver'])
            ->latest('created_at');
    }

    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.view');

        $transfers = $this->transfers($request)->get();
        $inTransit = $transfers->where('status', 'in_transit')->sortBy('dispatched_at')->values();
        $discrepancies = $transfers->where('status', 'received_with_discrepancy')->values();
        $overdue = $inTransit->filter(fn ($transfer) => $transfer->dispatched_at && $transfer->dispatched_at->lte(now()->subHours(24)))->count();

        $summary = $discrepancies->groupBy(fn ($transfer) => $transfer->to_warehouse_id . ':' . $transfer->product_id)
            ->map(function ($items) {
                $first = $items->first();

                return (object) [
                    'warehouse' => $first->toWarehouse?->name ?? 'Unknown warehouse',
                    'product' => $first->product?->name ?? 'Unknown product',
                    'count' => $items->count(),
                    'expected' => $items->sum(fn ($item) => (float) $item->quantity),
                    'received' => $items->sum(fn ($item) => (float) $item->received_quantity),
                    'shortage' => $items->sum(fn ($item) => max(0, (float) $item->quantity - (float) $item->received_quantity)),
                ];
            })->sortByDesc('shortage')->values();

        $filters = $request->only(['status', 'from_date', 'to_date']);

        return view('inventory.transfers.reconciliation', compact('transfers', 'inTransit', 'discrepancies', 'summary', 'overdue', 'filters'));
    }

    public function export(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'inventory.view');

        $transfers = $this->transfers($request)->get();
        $filename = 'warehouse-transfer-reconciliation-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($transfers) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Transfer', 'Status', 'Product SKU', 'Product', 'Source warehouse', 'Destination warehouse', 'Expected quantity', 'Received quantity', 'Shortage', 'Created at', 'Dispatched at', 'Received at', 'Created by', 'Dispatched by', 'Received by', 'Discrepancy notes']);

            foreach ($transfers as $transfer) {
                fputcsv($output, [
                    $transfer->transfer_number,
                    $transfer->status,
                    $transfer->product?->sku,
                    $transfer->product?->name,
                    $transfer->fromWarehouse?->name,
                    $transfer->toWarehouse?->name,
                    $transfer->quantity,
                    $transfer->received_quantity,
                    $transfer->received_quantity === null ? null : max(0, (float) $transfer->quantity - (float) $transfer->received_quantity),
                    $transfer->created_at?->toDateTimeString(),
                    $transfer->dispatched_at?->toDateTimeString(),
                    $transfer->received_at?->toDateTimeString(),
                    $transfer->creator?->name,
                    $transfer->dispatcher?->name,
                    $transfer->receiver?->name,
                    $transfer->discrepancy_notes,
                ]);
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
