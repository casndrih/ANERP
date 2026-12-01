<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            abort_unless($invoice && $invoice->status === 'posted' && $invoice->currency === 'PGK'
                && (int) $invoice->customer_id === (int) $record->customer_id
                && (int) ($invoice->branch_id ?? 0) === (int) ($record->branch_id ?? 0), 422, 'The source invoice is no longer valid.');
            $verified = (float) DB::table('customer_gst_withholding_certificates')->where('customer_invoice_id', $invoice->id)
                ->where('status', 'verified')->sum('withheld_amount');
            abort_if(round($verified + (float) $record->withheld_amount, 2) > (float) $invoice->gst_amount + 0.01, 422, 'Verified Section 65A certificates exceed the source invoice GST amount.');
            $date = \Carbon\Carbon::parse($record->withholding_date);
            $periodFrom = $date->copy()->startOfMonth()->toDateString();
            $periodTo = $date->copy()->endOfMonth()->toDateString();
            abort_if(DB::table('gst_returns')->where('company_id', $companyId)
                ->where('period_from', $periodFrom)->where('period_to', $periodTo)->exists(), 409,
                'A GST return snapshot already exists for this period. Do not add evidence after return preparation.');

            $ar = Account::where('company_id', $companyId)->where('account_code', '1100')->firstOrFail();
            abort_unless($ar->account_type === 'asset', 422, 'Accounts receivable control account 1100 must be an asset.');
            $withheld = Account::firstOrCreate(
                ['company_id' => $companyId, 'account_code' => '1310'],
                ['name' => 'GST withheld receivable', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => false, 'is_active' => true]
            );
            abort_unless($withheld->account_type === 'asset', 422, 'Account 1310 must be an asset account.');
            $journal = JournalEntry::create([
                'company_id' => $companyId, 'branch_id' => $record->branch_id,
                'journal_number' => 'JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date' => $record->withholding_date, 'source' => 'customer_gst_withholding',
                'status' => 'posted', 'description' => 'Section 65A withholding certificate '.$record->certificate_number,
                'created_by' => $record->created_by, 'posted_by' => $request->user()->id, 'posted_at' => now(),
            ]);
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $withheld->id,
                'description' => 'GST withheld receivable · '.$record->certificate_number, 'debit' => $record->withheld_amount, 'credit' => 0]);
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $ar->id,
                'description' => 'Reduce customer receivable · '.$record->certificate_number, 'debit' => 0, 'credit' => $record->withheld_amount]);
            DB::table('customer_gst_withholding_certificates')->where('id', $record->id)->update([
                'status' => 'verified', 'journal_entry_id' => $journal->id,
                'verified_by' => $request->user()->id, 'verified_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'Section 65A certificate verified and posted to GST withheld receivable and customer accounts receivable.');
    }

    public function reverse(Request $request, int $certificate)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($certificate, $companyId, $branchId, $request) {
            $record = DB::table('customer_gst_withholding_certificates')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->lockForUpdate()->find($certificate);
            abort_unless($record && $record->status === 'verified' && $record->journal_entry_id, 409,
                'Only posted, verified certificates can be reversed.');
            abort_if((int) $record->verified_by === (int) $request->user()->id, 403,
                'The verifier cannot reverse their own certificate.');
            $date = \Carbon\Carbon::parse($record->withholding_date);
            abort_if(DB::table('gst_returns')->where('company_id', $companyId)
                ->where('period_from', $date->copy()->startOfMonth()->toDateString())
                ->where('period_to', $date->copy()->endOfMonth()->toDateString())->exists(), 409,
                'A GST return snapshot exists for this period; the certificate cannot be reversed.');
            $original = JournalEntry::with('lines')->where('company_id', $companyId)->findOrFail($record->journal_entry_id);
            $journal = JournalEntry::create([
                'company_id' => $companyId, 'branch_id' => $record->branch_id,
                'journal_number' => 'JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date' => now()->toDateString(), 'source' => 'customer_gst_withholding_reversal',
                'status' => 'posted', 'description' => 'Reverse Section 65A certificate '.$record->certificate_number,
                'created_by' => $request->user()->id, 'posted_by' => $request->user()->id, 'posted_at' => now(),
            ]);
            foreach ($original->lines as $line) {
                JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $line->account_id,
                    'description' => 'Reversal · '.$record->certificate_number, 'debit' => $line->credit, 'credit' => $line->debit]);
            }
            DB::table('customer_gst_withholding_certificates')->where('id', $record->id)->update([
                'status' => 'reversed', 'reversal_journal_entry_id' => $journal->id,
                'reversed_by' => $request->user()->id, 'reversed_at' => now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('status', 'Section 65A certificate accounting entry reversed.');
    }
}
