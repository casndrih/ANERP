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
            'frequency' => ['required', 'in:monthly'],
            'deferred_import_liability' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'exempt_input_adjustment' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'private_use_input_adjustment' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'adjustment_evidence_reference' => ['nullable', 'string', 'max:120'],
            'province_sales' => ['nullable', 'array'],
            'province_sales.*' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $from = Carbon::parse($data['period_from'])->startOfDay();
        $to = Carbon::parse($data['period_to'])->startOfDay();
        if ($from->day !== 1 || !$to->isLastOfMonth() || !$from->copy()->addMonthNoOverflow()->subDay()->isSameDay($to)) {
            throw ValidationException::withMessages(['period_to' => 'The G1 return period must be one complete calendar month.']);
        }
         $company = Company::findOrFail($companyId);
        abort_unless($company->gst_registered, 422, 'The company must be marked GST registered before preparing a return.');

        DB::transaction(function () use ($companyId, $branchId, $data, $from, $to, $request, $company) {
            $duplicate = DB::table('gst_returns')->where('company_id', $companyId)
                ->where('period_from', $from->toDateString())->where('period_to', $to->toDateString())
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId), fn ($q) => $q->whereNull('branch_id'))
                ->lockForUpdate()->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['period_from' => 'A return already exists for this company, branch and period. Use an adjustment return for post-filing corrections.']);
            }
            $s = $this->calculate($companyId, $branchId, $from, $to);
            $deferredImport = round((float) ($data['deferred_import_liability'] ?? 0), 2);
            $exemptAdjustment = round((float) ($data['exempt_input_adjustment'] ?? 0), 2);
            $privateAdjustment = round((float) ($data['private_use_input_adjustment'] ?? 0), 2);

            if ($deferredImport > 0) {
                abort_unless((bool) $company->gst_deferral_approved, 422, 'G1 line 7 is restricted to companies with current IRC GST import-deferral approval.');
                abort_unless($company->gst_deferral_effective_from && $company->gst_deferral_effective_from <= $from->toDateString()
                    && (!$company->gst_deferral_effective_to || $company->gst_deferral_effective_to >= $to->toDateString()), 422, 'The IRC import-deferral approval does not cover this GST return period.');
                abort_unless(trim((string) ($data['adjustment_evidence_reference'] ?? '')) === trim((string) $company->gst_deferral_approval_reference), 422, 'Enter the exact IRC import-deferral approval reference recorded in company GST settings.');
            }
            if (($deferredImport + $exemptAdjustment + $privateAdjustment) > 0 && blank($data['adjustment_evidence_reference'] ?? null)) {
                throw ValidationException::withMessages(['adjustment_evidence_reference' => 'Provide the approved deferral reference or supporting input-adjustment workpaper reference.']);
            }
            $section65aCertificates = DB::table('customer_gst_withholding_certificates')->where('company_id', $companyId)->where('status', 'verified')
                ->whereBetween('withholding_date', [$from->toDateString(), $to->toDateString()])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('withholding_date')->get();
            $section65aCredit = round((float) $section65aCertificates->sum('withheld_amount'), 2);
            $line13 = round($s['output'] + $deferredImport, 2);
            $line12 = round($s['input_before_adjustments'] + $deferredImport - $exemptAdjustment - $privateAdjustment, 2);
            if ($line12 < -0.01) throw ValidationException::withMessages(['exempt_input_adjustment' => 'Input credit adjustments cannot exceed GST paid on business inputs.']);
            $line15 = round($line13 - $line12, 2);
            $settlementBalance = round($line15 - $section65aCredit, 2);
            $outputDifference = round($s['ledger_output'] - $line13, 2);
            $inputDifference = round($s['ledger_input'] - $line12, 2);
            $reconciliationStatus = abs($outputDifference) <= .01 && abs($inputDifference) <= .01 ? 'reconciled' : 'mismatch';
            $provinceSales = $this->buildProvinceSchedule($data['province_sales'] ?? [], $s['summary']['taxable_sales_pgk'], $line15);
            $summary = $s['summary'];
            $summary['deferred_import_liability_pgk'] = $deferredImport;
            $summary['input_gst_before_adjustments_pgk'] = $s['input_before_adjustments'];
            $summary['exempt_sales_input_adjustment_pgk'] = $exemptAdjustment;
            $summary['private_use_input_adjustment_pgk'] = $privateAdjustment;
            $summary['input_credits_line12_pgk'] = $line12;
            $summary['g1_line_7_deferred_import_liability_pgk'] = $deferredImport;
            $summary['g1_line_8_input_gst_pgk'] = round($s['input_before_adjustments'] + $deferredImport, 2);
            $summary['g1_line_9_exempt_sales_input_adjustment_pgk'] = $exemptAdjustment;
            $summary['g1_line_10_private_use_input_adjustment_pgk'] = $privateAdjustment;
            $summary['g1_line_11_total_input_adjustments_pgk'] = round($exemptAdjustment + $privateAdjustment, 2);
            $summary['g1_line_12_input_credits_pgk'] = $line12;
            $summary['g1_line_13_output_debits_pgk'] = $line13;
            $summary['g1_line_14_input_credits_pgk'] = $line12;
            $summary['g1_line_15_gst_payable_refundable_pgk'] = $line15;
            $summary['g1_line_16_section65a_credit_pgk'] = $section65aCredit;
            $summary['section65a_credit_allowable_pgk'] = $section65aCredit;
            $summary['section65a_certificate_evidence'] = $section65aCertificates->map(fn ($certificate) => [
                'certificate_number' => $certificate->certificate_number,
                'withholding_date' => $certificate->withholding_date,
                'withheld_amount' => (float) $certificate->withheld_amount,
                'evidence_reference' => $certificate->evidence_reference,
                'verified_by' => (int) $certificate->verified_by,
            ])->all();
            $summary['net_payable_pgk'] = round($s['output'] + $deferredImport - $summary['input_credits_line12_pgk'], 2);
            $summary['provincial_sales'] = $provinceSales;
            $schedule = $s['schedule'];
            $schedule['g1_manual_adjustments'] = [[
                'number' => 'G1 L7/L9/L10', 'date' => $to->toDateString(),
                'net' => $deferredImport, 'gst' => 0.0,
                'deferred_import_liability' => $deferredImport,
                'exempt_input_adjustment' => $exemptAdjustment,
                'private_use_input_adjustment' => $privateAdjustment,
                'evidence_reference' => $data['adjustment_evidence_reference'] ?? null,
                'section65a_reference' => null,
            ]];
            $schedule['section65a_certificates'] = $section65aCertificates->map(fn ($certificate) => [
                'number' => $certificate->certificate_number, 'date' => $certificate->withholding_date,
                'net' => 0.0, 'gst' => (float) $certificate->withheld_amount,
            ])->all();
            DB::table('gst_returns')->insert([
                'company_id' => $companyId, 'branch_id' => $branchId, 'scope_key' => $branchId ? 'branch:'.$branchId : 'company',
                'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(),
                'frequency' => $data['frequency'], 'due_date' => $to->copy()->addMonthNoOverflow()->day(21)->toDateString(),
                'output_gst' => $line13, 'input_gst' => $line12, 'section65a_credit' => $section65aCredit,
                'deferred_import_liability' => $deferredImport, 'exempt_input_adjustment' => $exemptAdjustment,
                'private_use_input_adjustment' => $privateAdjustment, 'adjustment_evidence_reference' => $data['adjustment_evidence_reference'] ?? null,
                'province_schedule' => json_encode($provinceSales, JSON_THROW_ON_ERROR),
                'section65a_reference' => null,
                'net_payable' => $summary['net_payable_pgk'], 'net_after_section65a_credit' => $settlementBalance,
                'ledger_output_gst' => $s['ledger_output'], 'ledger_input_gst' => $s['ledger_input'],
                'output_difference' => $outputDifference, 'input_difference' => $inputDifference,
                'reconciliation_status' => $reconciliationStatus,
                'supporting_schedule' => json_encode($schedule, JSON_THROW_ON_ERROR),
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
        $provinceRows = json_decode($r->province_schedule ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        $summary = json_decode($r->summary_snapshot, true, 512, JSON_THROW_ON_ERROR);
        return response()->streamDownload(function () use ($schedule, $provinceRows, $summary) {
            $f = fopen('php://output', 'w');
            fputcsv($f, ['Schedule', 'Document / Province', 'Date', 'Taxable sales / Net PGK', 'GST PGK']);
            foreach ($summary as $key => $value) if (is_scalar($value)) fputcsv($f, ['G1 summary', $key, '', $value, '']);
            foreach ($schedule as $type => $rows) foreach ($rows as $row) fputcsv($f, [$type, $row['number'], $row['date'], $row['net'], $row['gst']]);
            foreach ($provinceRows as $row) fputcsv($f, ['Sales by province', $row['province'], '', $row['taxable_sales'], $row['gst_allocated']]);
            fclose($f);
        }, 'ANERP-GST-supporting-schedule.csv');
    }

    private function calculate(int $companyId, ?int $branchId, Carbon $from, Carbon $to): array
    {
        $sales = DB::table('customer_invoices')->where('company_id', $companyId)->where('status', 'posted')
            ->whereIn('gst_treatment', ['standard', 'zero_rated', 'exempt'])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()]);
        $debit = DB::table('customer_debit_notes')->where('company_id', $companyId)->where('status', 'posted')->whereIn('gst_treatment', ['standard', 'zero_rated', 'exempt'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('debit_note_date', [$from->toDateString(), $to->toDateString()]);
        $credit = DB::table('customer_credit_notes')->where('company_id', $companyId)->where('status', 'posted')->whereIn('gst_treatment', ['standard', 'zero_rated', 'exempt'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('credit_note_date', [$from->toDateString(), $to->toDateString()]);

        // IRC G1 is invoice-basis: line 1 includes GST, and line 6 is line 5 divided by eleven.
        $totalSales = (float) (clone $sales)->sum('amount') + (float) (clone $debit)->sum('amount') - (float) (clone $credit)->sum('amount');
        $exemptSales = (float) (clone $sales)->where('gst_treatment', 'exempt')->sum('amount')
            + (float) (clone $debit)->where('gst_treatment', 'exempt')->sum('amount')
            - (float) (clone $credit)->where('gst_treatment', 'exempt')->sum('amount');
        $zeroRatedSales = (float) (clone $sales)->where('gst_treatment', 'zero_rated')->sum('amount')
            + (float) (clone $debit)->where('gst_treatment', 'zero_rated')->sum('amount')
            - (float) (clone $credit)->where('gst_treatment', 'zero_rated')->sum('amount');
        $taxableSales = round($totalSales - $exemptSales - $zeroRatedSales, 2);
        abort_if($taxableSales < -0.01, 422, 'Credit notes exceed sales for this GST period.');
        $output = round(max(0, $taxableSales) / 11, 2);

        $bills = DB::table('supplier_bills')->where('company_id', $companyId)->where('status', 'posted')->where('input_tax_credit_eligible', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('bill_date', [$from->toDateString(), $to->toDateString()]);
        $scn = DB::table('supplier_credit_notes')->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_credit_notes.supplier_bill_id')->where('supplier_credit_notes.company_id', $companyId)->where('supplier_credit_notes.status', 'posted')->where('supplier_bills.input_tax_credit_eligible', true)
            ->when($branchId, fn ($q) => $q->where('supplier_credit_notes.branch_id', $branchId))->whereBetween('supplier_credit_notes.credit_note_date', [$from->toDateString(), $to->toDateString()]);
        $stockReturns = DB::table('supplier_stock_returns')->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_stock_returns.supplier_bill_id')->where('supplier_stock_returns.company_id', $companyId)->where('supplier_stock_returns.status', 'posted')->where('supplier_bills.input_tax_credit_eligible', true)
            ->when($branchId, fn ($q) => $q->where('supplier_stock_returns.branch_id', $branchId))->whereBetween('supplier_stock_returns.return_date', [$from->toDateString(), $to->toDateString()]);
        $inputBeforeAdjustments = (float) (clone $bills)->sum('gst_amount')
            - (float) (clone $scn)->sum('supplier_credit_notes.gst_amount')
            - (float) (clone $stockReturns)->sum('supplier_stock_returns.gst_amount');

        $ledger = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')->when($branchId, fn ($q) => $q->where('journal_entries.branch_id', $branchId))
            ->whereBetween('journal_entries.journal_date', [$from->toDateString(), $to->toDateString()]);
        $ledgerOutput = (float) (clone $ledger)->where('accounts.account_code', '2100')->selectRaw('COALESCE(SUM(journal_lines.credit-journal_lines.debit),0) as v')->value('v');
        $ledgerInput = (float) (clone $ledger)->where('accounts.account_code', '1300')->selectRaw('COALESCE(SUM(journal_lines.debit-journal_lines.credit),0) as v')->value('v');
        $od = round($ledgerOutput - $output, 2); $id = round($ledgerInput - $inputBeforeAdjustments, 2);
        $schedule = [
            'sales_invoices' => $this->rows(clone $sales, 'invoice_number', 'invoice_date'),
            'customer_debit_notes' => $this->rows(clone $debit, 'debit_note_number', 'debit_note_date'),
            'customer_credit_notes' => $this->rows(clone $credit, 'credit_note_number', 'credit_note_date'),
            'supplier_bills' => $this->rows(clone $bills, 'bill_number', 'bill_date'),
            'supplier_credit_notes' => $this->rows((clone $scn)->select('supplier_credit_notes.*'), 'credit_note_number', 'credit_note_date'),
            'supplier_stock_returns' => $this->rows((clone $stockReturns)->select('supplier_stock_returns.*'), 'credit_note_number', 'return_date'),
        ];
        return [
            'output' => $output, 'input' => round($inputBeforeAdjustments, 2),
            'input_before_adjustments' => round($inputBeforeAdjustments, 2),
            'ledger_output' => round($ledgerOutput, 2), 'ledger_input' => round($ledgerInput, 2),
            'output_diff' => $od, 'input_diff' => $id,
            'status' => abs($od) <= .01 && abs($id) <= .01 ? 'reconciled' : 'mismatch',
            'summary' => [
                'g1_line_1_total_sales_pgk' => round($totalSales, 2),
                'g1_line_2_exempt_sales_pgk' => round($exemptSales, 2),
                'g1_line_3_zero_rated_sales_pgk' => round($zeroRatedSales, 2),
                'g1_line_5_taxable_sales_pgk' => round($taxableSales, 2),
                'taxable_sales_pgk' => round($taxableSales, 2),
                'g1_line_6_output_debits_pgk' => $output,
                'g1_line_7_deferred_import_liability_pgk' => 0.0,
                'g1_line_8_input_gst_pgk' => round($inputBeforeAdjustments, 2),
                'g1_line_9_exempt_sales_input_adjustment_pgk' => 0.0,
                'g1_line_10_private_use_input_adjustment_pgk' => 0.0,
                'g1_line_12_input_credits_pgk' => round($inputBeforeAdjustments, 2),
                'g1_line_13_output_debits_pgk' => $output,
                'g1_line_14_input_credits_pgk' => round($inputBeforeAdjustments, 2),
                'g1_line_15_gst_payable_refundable_pgk' => round($output - $inputBeforeAdjustments, 2),
                'g1_line_16_section65a_credit_pgk' => 0.0,
                'total_sales_pgk' => round($totalSales, 2),
                'exempt_sales_pgk' => round($exemptSales, 2),
                'zero_rated_sales_pgk' => round($zeroRatedSales, 2),
                'eligible_input_gst_pgk' => round($inputBeforeAdjustments, 2),
                'net_payable_pgk' => round($output - $inputBeforeAdjustments, 2),
            ],
            'schedule' => $schedule,
        ];
    }

    private function buildProvinceSchedule(array $provinceSales, float $taxableSales, float $gstPayable): array
    {
        $provinces = [
            'Autonomous Region of Bougainville', 'Central', 'Chimbu', 'East New Britain', 'East Sepik',
            'Eastern Highlands', 'Enga', 'Gulf', 'Hela', 'Jiwaka', 'Madang', 'Manus', 'Milne Bay',
            'Morobe', 'National Capital District', 'New Ireland', 'Oro', 'Sandaun', 'Southern Highlands',
            'West New Britain', 'Western Highlands', 'Western Province',
        ];
        foreach (array_keys($provinceSales) as $province) {
            if (!in_array($province, $provinces, true)) {
                throw ValidationException::withMessages(['province_sales' => 'Select a province from the PNG G1 provincial schedule.']);
            }
        }
        $rows = [];
        foreach ($provinces as $province) {
            $amount = round((float) ($provinceSales[$province] ?? 0), 2);
            if ($amount > 0) $rows[] = ['province' => $province, 'taxable_sales' => $amount, 'gst_allocated' => 0.0];
        }
        if ($gstPayable <= 0) return [];
        $sum = round(array_sum(array_column($rows, 'taxable_sales')), 2);
        if (abs($sum - $taxableSales) > 0.01) {
            throw ValidationException::withMessages(['province_sales' => 'Provincial taxable sales must add up exactly to G1 line 5 taxable sales.']);
        }
        $allocated = 0.0;
        foreach ($rows as $index => &$row) {
            $row['gst_allocated'] = $index === array_key_last($rows)
                ? round($gstPayable - $allocated, 2)
                : round($gstPayable * $row['taxable_sales'] / max($taxableSales, 0.01), 2);
            $allocated += $row['gst_allocated'];
        }
        unset($row);
        return $rows;
    }

    private function rows($query, string $number, string $date): array
    {
        return $query->get()->map(fn ($r) => ['id' => $r->id, 'number' => $r->{$number} ?? (string) $r->id,
            'date' => $r->{$date}, 'net' => (float) ($r->net_amount ?? 0), 'gst' => (float) ($r->gst_amount ?? 0)])->all();
    }
}
