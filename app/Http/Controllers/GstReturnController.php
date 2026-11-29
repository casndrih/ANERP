<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Support\CompanyAuthorizer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GstReturnController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        return view('finance.gst-returns.index', [
            'company' => Company::findOrFail($companyId),
            'returns' => DB::table('gst_returns')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->latest('period_to')->limit(100)->get(),
            'assignedBranchId' => $branchId,
        ]);
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'period_from' => ['required', 'date'], 'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'frequency' => ['required', 'in:monthly,quarterly'],
            'section65a_credit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'section65a_reference' => ['nullable', 'string', 'max:120'],
        ]);
        $from = Carbon::parse($data['period_from'])->startOfDay();
        $to = Carbon::parse($data['period_to'])->startOfDay();
        $months = $data['frequency'] === 'monthly' ? 1 : 3;
        if ($from->day !== 1 || !$to->isLastOfMonth() || !$from->copy()->addMonthsNoOverflow($months)->subDay()->isSameDay($to)) {
            throw ValidationException::withMessages(['period_to' => 'Select a complete calendar month or quarter matching the filing frequency.']);
        }
        abort_unless(Company::findOrFail($companyId)->gst_registered, 422, 'The company must be marked GST registered before preparing a return.');

        DB::transaction(function () use ($companyId, $branchId, $data, $from, $to, $request) {
            $duplicate = DB::table('gst_returns')->where('company_id', $companyId)
                ->where('period_from', $from->toDateString())->where('period_to', $to->toDateString())
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
                ->lockForUpdate()->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['period_from' => 'A return already exists for this company, branch and period. Use an adjustment return for post-filing corrections.']);
            }
            $s = $this->calculate($companyId, $branchId, $from, $to);
            $section65aCredit = round((float) ($data['section65a_credit'] ?? 0), 2);
            if ($section65aCredit > 0 && blank($data['section65a_reference'] ?? null)) {
                throw ValidationException::withMessages(['section65a_reference' => 'Record the supporting IRC withholding certificate or reference for a Section 65A credit.']);
            }
            $summary = $s['summary'];
            $summary['section65a_credit_allowable_pgk'] = $section65aCredit;
            $summary['net_payable_pgk'] = round($s['output'] - $s['input'] - $section65aCredit, 2);
            DB::table('gst_returns')->insert([
                'company_id' => $companyId, 'branch_id' => $branchId, 'scope_key' => $branchId ? 'branch:'.$branchId : 'company',
                'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(),
                'frequency' => $data['frequency'], 'due_date' => $to->copy()->addMonthNoOverflow()->day(21)->toDateString(),
                'output_gst' => $s['output'], 'input_gst' => $s['input'], 'section65a_credit' => $section65aCredit,
                'section65a_reference' => $data['section65a_reference'] ?? null,
                'net_payable' => round($s['output'] - $s['input'] - $section65aCredit, 2),
                'ledger_output_gst' => $s['ledger_output'], 'ledger_input_gst' => $s['ledger_input'],
                'output_difference' => $s['output_diff'], 'input_difference' => $s['input_diff'],
                'reconciliation_status' => $s['status'],
                'supporting_schedule' => json_encode($s['schedule'], JSON_THROW_ON_ERROR),
                'summary_snapshot' => json_encode($summary, JSON_THROW_ON_ERROR),
                'status' => 'draft', 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'GST return draft prepared with supporting schedules and ledger reconciliation.');
    }

    public function approve(Request $request, int $gstReturn)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($gstReturn, $companyId, $branchId, $request) {
            $r = DB::table('gst_returns')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->lockForUpdate()->find($gstReturn);
            abort_unless($r && $r->status === 'draft', 409, 'Only draft GST returns can be approved.');
            abort_if((int) $r->created_by === (int) $request->user()->id, 403, 'The preparer cannot approve their own return.');
            abort_unless($r->reconciliation_status === 'reconciled' && abs((float) $r->output_difference) <= .01 && abs((float) $r->input_difference) <= .01, 422, 'GST control accounts do not reconcile. Resolve differences before approval.');
            DB::table('gst_returns')->where('id', $r->id)->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now()]);
        });
        return back()->with('status', 'GST return approved by an independent finance user.');
    }

    public function file(Request $request, int $gstReturn)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate(['filing_reference' => ['required', 'string', 'max:120']]);
        DB::transaction(function () use ($gstReturn, $companyId, $branchId, $request, $data) {
            $r = DB::table('gst_returns')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->lockForUpdate()->find($gstReturn);
            abort_unless($r && $r->status === 'approved', 409, 'Only approved GST returns can be marked filed.');
            abort_if((int) $r->created_by === (int) $request->user()->id, 403, 'The preparer cannot file their own return.');
            DB::table('gst_returns')->where('id', $r->id)->update(['status' => 'filed', 'filing_reference' => $data['filing_reference'], 'filed_by' => $request->user()->id, 'filed_at' => now(), 'updated_at' => now()]);
        });
        return back()->with('status', 'GST return marked filed and locked. Corrections require a separate adjustment return.');
    }

    public function export(Request $request, int $gstReturn)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $r = DB::table('gst_returns')->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->find($gstReturn);
        abort_unless($r, 404);
        $schedule = json_decode($r->supporting_schedule, true, 512, JSON_THROW_ON_ERROR);
        return response()->streamDownload(function () use ($schedule) {
            $f = fopen('php://output', 'w');
            fputcsv($f, ['Document type', 'Document number', 'Date', 'Net PGK', 'GST PGK']);
            foreach ($schedule as $type => $rows) foreach ($rows as $row) fputcsv($f, [$type, $row['number'], $row['date'], $row['net'], $row['gst']]);
            fclose($f);
        }, 'ANERP-GST-supporting-schedule.csv');
    }

    private function calculate(int $companyId, ?int $branchId, Carbon $from, Carbon $to): array
    {
        $sales = DB::table('customer_invoices')->where('company_id', $companyId)->where('status', 'posted')
            ->whereIn('gst_treatment', ['standard', 'zero_rated', 'exempt'])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()]);
        $debit = DB::table('customer_debit_notes')->where('company_id', $companyId)->where('status', 'posted')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('debit_note_date', [$from->toDateString(), $to->toDateString()]);
        $credit = DB::table('customer_credit_notes')->where('company_id', $companyId)->where('status', 'posted')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('credit_note_date', [$from->toDateString(), $to->toDateString()]);
        $output = (float) (clone $sales)->where('gst_treatment', 'standard')->sum('gst_amount')
            + (float) (clone $debit)->where('gst_treatment', 'standard')->sum('gst_amount')
            - (float) (clone $credit)->where('gst_treatment', 'standard')->sum('gst_amount');
        
        $salesNet = (float) (clone $sales)->sum('amount') + (float) (clone $debit)->sum('amount') - (float) (clone $credit)->sum('amount');
        $taxableSales = (float) (clone $sales)->where('gst_treatment', 'standard')->sum('amount')
            + (float) (clone $debit)->where('gst_treatment', 'standard')->sum('amount')
            - (float) (clone $credit)->where('gst_treatment', 'standard')->sum('amount');
        $exemptSales = (float) (clone $sales)->where('gst_treatment', 'exempt')->sum('amount')
            + (float) (clone $debit)->where('gst_treatment', 'exempt')->sum('amount')
            - (float) (clone $credit)->where('gst_treatment', 'exempt')->sum('amount');
        $zeroRatedSales = (float) (clone $sales)->where('gst_treatment', 'zero_rated')->sum('amount')
            + (float) (clone $debit)->where('gst_treatment', 'zero_rated')->sum('amount')
            - (float) (clone $credit)->where('gst_treatment', 'zero_rated')->sum('amount');
        $bills = DB::table('supplier_bills')->where('company_id', $companyId)->where('status', 'posted')->where('input_tax_credit_eligible', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('bill_date', [$from->toDateString(), $to->toDateString()]);
        $scn = DB::table('supplier_credit_notes')->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_credit_notes.supplier_bill_id')->where('supplier_credit_notes.company_id', $companyId)->where('supplier_credit_notes.status', 'posted')->where('supplier_bills.input_tax_credit_eligible', true)
            ->when($branchId, fn ($q) => $q->where('supplier_credit_notes.branch_id', $branchId))->whereBetween('supplier_credit_notes.credit_note_date', [$from->toDateString(), $to->toDateString()]);
        $stockReturns = DB::table('supplier_stock_returns')->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_stock_returns.supplier_bill_id')->where('supplier_stock_returns.company_id', $companyId)->where('supplier_stock_returns.status', 'posted')->where('supplier_bills.input_tax_credit_eligible', true)
            ->when($branchId, fn ($q) => $q->where('supplier_stock_returns.branch_id', $branchId))->whereBetween('supplier_stock_returns.return_date', [$from->toDateString(), $to->toDateString()]);
        $input = (float) (clone $bills)->sum('gst_amount') - (float) (clone $scn)->sum('gst_amount') - (float) (clone $stockReturns)->sum('gst_amount');
        $eligiblePurchases = (float) (clone $bills)->sum('net_amount') - (float) (clone $scn)->sum('supplier_credit_notes.net_amount') - (float) (clone $stockReturns)->sum('supplier_stock_returns.net_amount');
        $section65a = 0.0; // G1 line 16 is a credit for GST withheld from this taxpayer's sales, not its G2 supplier remittances.
        $ledger = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')->when($branchId, fn ($q) => $q->where('journal_entries.branch_id', $branchId))
            ->whereBetween('journal_entries.journal_date', [$from->toDateString(), $to->toDateString()]);
        $ledgerOutput = (float) (clone $ledger)->where('accounts.account_code', '2100')->selectRaw('COALESCE(SUM(journal_lines.credit-journal_lines.debit),0) as v')->value('v');
        $ledgerInput = (float) (clone $ledger)->where('accounts.account_code', '1300')->selectRaw('COALESCE(SUM(journal_lines.debit-journal_lines.credit),0) as v')->value('v');
        $od = round($ledgerOutput - $output, 2); $id = round($ledgerInput - $input, 2);
        $schedule = [
            'sales_invoices' => $this->rows(clone $sales, 'invoice_number', 'invoice_date'),
            'customer_debit_notes' => $this->rows(clone $debit, 'debit_note_number', 'debit_note_date'),
            'customer_credit_notes' => $this->rows(clone $credit, 'credit_note_number', 'credit_note_date'),
            'supplier_bills' => $this->rows(clone $bills, 'bill_number', 'bill_date'),
            'supplier_credit_notes' => $this->rows((clone $scn)->select('supplier_credit_notes.*'), 'credit_note_number', 'credit_note_date'),
            'supplier_stock_returns' => $this->rows((clone $stockReturns)->select('supplier_stock_returns.*'), 'return_number', 'return_date'),
        ];
        return ['output' => round($output, 2), 'input' => round($input, 2), 'section65a' => round($section65a, 2),
            'ledger_output' => round($ledgerOutput, 2), 'ledger_input' => round($ledgerInput, 2), 'output_diff' => $od, 'input_diff' => $id,
            'status' => abs($od) <= .01 && abs($id) <= .01 ? 'reconciled' : 'mismatch',
            'summary' => ['total_sales_pgk' => round($salesNet, 2), 'taxable_sales_pgk' => round($taxableSales, 2), 'exempt_sales_pgk' => round($exemptSales, 2), 'zero_rated_sales_pgk' => round($zeroRatedSales, 2), 'eligible_purchases_pgk' => round($eligiblePurchases, 2), 'output_gst_pgk' => round($output, 2), 'eligible_input_gst_pgk' => round($input, 2), 'section65a_credit_allowable_pgk' => 0.0, 'net_payable_before_line16_pgk' => round($output - $input, 2)],
            'schedule' => $schedule];
    }

    private function rows($query, string $number, string $date): array
    {
        return $query->get()->map(fn ($r) => ['id' => $r->id, 'number' => $r->{$number} ?? (string) $r->id,
            'date' => $r->{$date}, 'net' => (float) ($r->net_amount ?? 0), 'gst' => (float) ($r->gst_amount ?? 0)])->all();
    }
}
