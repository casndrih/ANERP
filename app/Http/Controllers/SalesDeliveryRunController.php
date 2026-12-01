<?php

namespace App\Http\Controllers;

use App\Models\SalesDeliveryRun;
use App\Models\SalesDeliveryRunStop;
use App\Models\SalesDispatch;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesDeliveryRunController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        return view('sales.delivery-runs.index', [
            'runs' => SalesDeliveryRun::with(['stops.dispatch.order.customer'])
                ->where('company_id', $companyId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->latest('scheduled_at')->paginate(25),
            'dispatches' => SalesDispatch::with('order.customer')
                ->where('company_id', $companyId)->whereIn('status', ['prepared', 'dispatched'])
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->whereDoesntHave('deliveryRunStop', fn ($query) => $query->whereHas('run', fn ($run) => $run->whereIn('status', ['planned', 'in_progress'])))
                ->get(),
        ]);
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'run_number' => ['required', 'string', 'max:80', Rule::unique('sales_delivery_runs')->where(fn ($query) => $query->where('company_id', $companyId))],
            'driver_name' => ['required', 'string', 'max:160'],
            'vehicle_reference' => ['required', 'string', 'max:100'],
            'scheduled_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'dispatch_ids' => ['required', 'array', 'min:1', 'max:50'],
            'dispatch_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $dispatches = SalesDispatch::where('company_id', $companyId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->whereIn('id', $data['dispatch_ids'])->whereIn('status', ['prepared', 'dispatched'])
                ->lockForUpdate()->get();

            if ($dispatches->count() !== count($data['dispatch_ids'])) {
                throw ValidationException::withMessages(['dispatch_ids' => 'Every stop must be a prepared or dispatched manifest in your company and branch.']);
            }
            if ($dispatches->pluck('branch_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['dispatch_ids' => 'A delivery run cannot combine dispatches from different branches.']);
            }

            $alreadyAssigned = DB::table('sales_delivery_run_stops')
                ->join('sales_delivery_runs', 'sales_delivery_runs.id', '=', 'sales_delivery_run_stops.sales_delivery_run_id')
                ->whereIn('sales_delivery_run_stops.sales_dispatch_id', $dispatches->pluck('id'))
                ->whereIn('sales_delivery_runs.status', ['planned', 'in_progress'])->exists();
            if ($alreadyAssigned) {
                throw ValidationException::withMessages(['dispatch_ids' => 'A dispatch is already assigned to an active route.']);
            }

            $run = SalesDeliveryRun::create([
                'company_id' => $companyId, 'branch_id' => $dispatches->first()->branch_id,
                'run_number' => $data['run_number'], 'driver_name' => $data['driver_name'],
                'vehicle_reference' => $data['vehicle_reference'], 'scheduled_at' => $data['scheduled_at'],
                'notes' => $data['notes'] ?? null, 'status' => 'planned', 'created_by' => $request->user()->id,
            ]);

            foreach (array_values($data['dispatch_ids']) as $index => $dispatchId) {
                DB::table('sales_delivery_run_stops')->insert([
                    'sales_delivery_run_id' => $run->id, 'sales_dispatch_id' => $dispatchId,
                    'stop_sequence' => $index + 1, 'status' => 'pending',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return back()->with('status', 'Delivery run planned. Stops remain in the selected sequence.');
    }

    public function start(Request $request, int $run)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $record = $this->scoped($request, $run);
        abort_unless($record->status === 'planned' && $record->stops->isNotEmpty(), 409, 'Only planned runs with stops can start.');

        $notReady = $record->stops->filter(fn ($stop) => !in_array($stop->dispatch?->status, ['dispatched', 'delivered'], true));
        if ($notReady->isNotEmpty()) {
            throw ValidationException::withMessages(['run' => 'Dispatch every manifest before starting the route: '.$notReady->pluck('dispatch.dispatch_number')->implode(', ')]);
        }

        DB::transaction(function () use ($record, $request) {
            foreach ($record->stops as $stop) {
                if ($stop->dispatch?->status === 'delivered') {
                    $stop->update([
                        'status' => 'delivered', 'delivery_outcome' => 'delivered',
                        'arrived_at' => $stop->arrived_at ?? $stop->dispatch->delivered_at ?? now(),
                        'departed_at' => $stop->dispatch->delivered_at ?? now(),
                        'resolved_at' => $stop->dispatch->delivered_at ?? now(),
                        'resolved_by' => $request->user()->id,
                    ]);
                }
            }
            $record->update(['status' => 'in_progress', 'started_at' => now(), 'started_by' => $request->user()->id]);
        });

        return back()->with('status', 'Delivery run started. Drivers can now record arrival and delivery outcomes at each stop.');
    }

    public function arrive(Request $request, int $run, int $stop)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $record = $this->scoped($request, $run);
        abort_unless($record->status === 'in_progress', 409, 'Stop arrival can only be recorded on an active run.');
        $stopRecord = $record->stops->firstWhere('id', $stop);
        abort_unless($stopRecord, 404);
        abort_unless($stopRecord->status === 'pending' && $stopRecord->dispatch?->status === 'dispatched', 409, 'Only a pending stop with a dispatched manifest can be marked arrived.');

        $stopRecord->update(['status' => 'arrived', 'arrived_at' => now()]);
        return back()->with('status', 'Arrival recorded for '.$stopRecord->dispatch->dispatch_number.'. Record proof of delivery or a failed-delivery reason before leaving.');
    }

    public function fail(Request $request, int $run, int $stop)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $data = $request->validate(['failure_reason' => ['required', 'string', 'max:1000']]);
        $record = $this->scoped($request, $run);
        abort_unless($record->status === 'in_progress', 409, 'A failed delivery can only be recorded on an active run.');
        $stopRecord = $record->stops->firstWhere('id', $stop);
        abort_unless($stopRecord, 404);
        abort_unless($stopRecord->status === 'arrived' && $stopRecord->dispatch?->status === 'dispatched', 409, 'Mark the stop arrived before recording a failed delivery.');

        $now = now();
        $stopRecord->update([
            'status' => 'failed', 'delivery_outcome' => 'failed',
            'failure_reason' => $data['failure_reason'], 'departed_at' => $now,
            'resolved_at' => $now, 'resolved_by' => $request->user()->id,
        ]);

        return back()->with('status', 'Failed delivery recorded. The manifest remains dispatched and can be assigned to a future run.');
    }

    public function complete(Request $request, int $run)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $record = $this->scoped($request, $run);
        abort_unless($record->status === 'in_progress', 409, 'Only active runs can complete.');

        $unresolved = $record->stops->filter(fn ($stop) => !in_array($stop->status, ['delivered', 'failed'], true)
            || ($stop->status === 'delivered' && $stop->dispatch?->status !== 'delivered')
            || ($stop->status === 'failed' && $stop->dispatch?->status !== 'dispatched'));
        if ($unresolved->isNotEmpty()) {
            throw ValidationException::withMessages(['run' => 'Resolve every stop with proof of delivery or a failed-delivery reason: '.$unresolved->pluck('dispatch.dispatch_number')->implode(', ')]);
        }

        $record->update(['status' => 'completed', 'completed_at' => now(), 'completed_by' => $request->user()->id]);
        return back()->with('status', 'Run completed. Delivered and failed stops are retained for audit; failed manifests can be re-routed.');
    }

    public function cancel(Request $request, int $run)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $record = $this->scoped($request, $run);
        abort_unless($record->status === 'planned', 409, 'Only planned runs can be cancelled.');
        $record->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $request->user()->id]);
        return back()->with('status', 'Run cancelled; dispatches can be reassigned.');
    }

    public function sheet(Request $request, int $run)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.view');
        $record = $this->scoped($request, $run);
        $record->load(['stops.dispatch.order.customer', 'stops.dispatch.lines.orderLine.product']);
        return view('sales.delivery-runs.sheet', ['run' => $record]);
    }

    private function scoped(Request $request, int $id): SalesDeliveryRun
    {
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        return SalesDeliveryRun::with(['stops.dispatch.order.customer'])
            ->where('company_id', $companyId)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->findOrFail($id);
    }
}
