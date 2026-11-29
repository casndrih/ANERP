<?php

namespace App\Http\Controllers;

use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerGstWithholdingCertificateController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        return view('finance.gst-withholding.index', [
            'customers' => DB::table('customers')->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'invoices' => DB::table('customer_invoices')->where('company_id', $companyId)->where('status', 'posted')
                ->where('currency', 'PGK')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderByDesc('invoice_date')->limit(200)->get(),
            'certificates' => DB::table('customer_gst_withholding_certificates')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->latest('withholding_date')->limit(100)->get(),
        ]);
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'customer_invoice_id' => ['required', 'integer', Rule::exists('customer_invoices', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('status', 'posted')->where('currency', 'PGK'))],
            'certificate_number' => ['required', 'string', 'max:120', Rule::unique('customer_gst_withholding_certificates')->where(fn ($q) => $q->where('company_id', $companyId))],
            'withholding_date' => ['required', 'date'],
            'withheld_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'evidence_reference' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $invoice = DB::table('customer_invoices')->where('company_id', $companyId)
                ->where('customer_id', $data['customer_id'])->where('status', 'posted')->where('currency', 'PGK')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->find($data['customer_invoice_id']);
            abort_unless($invoice, 404);
            $amount = round((float) $data['withheld_amount'], 2);
            $reserved = (float) DB::table('customer_gst_withholding_certificates')
                ->where('customer_invoice_id', $invoice->id)->whereIn('status', ['draft', 'verified'])->sum('withheld_amount');
            if (round($reserved + $amount, 2) > (float) $invoice->gst_amount + 0.01) {
                throw ValidationException::withMessages(['withheld_amount' => 'Total Section 65A certificates for this invoice cannot exceed its recorded GST amount.']);
            }
            DB::table('customer_gst_withholding_certificates')->insert([
                'company_id' => $companyId, 'branch_id' => $branchId ?? $invoice->branch_id,
                'customer_id' => $invoice->customer_id, 'customer_invoice_id' => $invoice->id,
                'certificate_number' => $data['certificate_number'], 'withholding_date' => $data['withholding_date'],
                'withheld_amount' => $amount, 'evidence_reference' => $data['evidence_reference'],
                'status' => 'draft', 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'Section 65A certificate saved as a draft for independent verification.');
    }

    public function verify(Request $request, int $certificate)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($certificate, $companyId, $branchId, $request) {
            $record = DB::table('customer_gst_withholding_certificates')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->lockForUpdate()->find($certificate);
            abort_unless($record && $record->status === 'draft', 409, 'Only draft certificates can be verified.');
            abort_if((int) $record->created_by === (int) $request->user()->id, 403, 'The certificate creator cannot verify their own evidence.');
            $invoice = DB::table('customer_invoices')->where('company_id', $companyId)->lockForUpdate()->find($record->customer_invoice_id);
            abort_unless($invoice && $invoice->status === 'posted' && (int) $invoice->customer_id === (int) $record->customer_id, 422, 'The source invoice is no longer valid.');
            $verified = (float) DB::table('customer_gst_withholding_certificates')->where('customer_invoice_id', $invoice->id)
                ->where('status', 'verified')->sum('withheld_amount');
            abort_if(round($verified + (float) $record->withheld_amount, 2) > (float) $invoice->gst_amount + 0.01, 422, 'Verified Section 65A certificates exceed the source invoice GST amount.');
            $date = \Carbon\Carbon::parse($record->withholding_date);
            $periodFrom = $date->copy()->startOfMonth()->toDateString();
            $periodTo = $date->copy()->endOfMonth()->toDateString();
            abort_if(DB::table('gst_returns')->where('company_id', $companyId)
                ->where('period_from', $periodFrom)->where('period_to', $periodTo)->exists(), 409,
                'A GST return snapshot already exists for this period. Do not add evidence after return preparation.');
            DB::table('customer_gst_withholding_certificates')->where('id', $record->id)->update([
                'status' => 'verified', 'verified_by' => $request->user()->id, 'verified_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'Section 65A certificate independently verified and available for its G1 period.');
    }
}
