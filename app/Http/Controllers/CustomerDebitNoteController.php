<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerDebitNoteController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $invoices = CustomerInvoice::with('customer')->where('company_id', $companyId)->where('status', 'posted')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest('invoice_date')->limit(200)->get();
        $notes = DB::table('customer_debit_notes')->join('customers', 'customers.id', '=', 'customer_debit_notes.customer_id')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'customer_debit_notes.customer_invoice_id')
            ->where('customer_debit_notes.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('customer_debit_notes.branch_id', $branchId))
            ->leftJoin('sales_dispatches', 'sales_dispatches.id', '=', 'customer_debit_notes.sales_dispatch_id')
            ->orderByDesc('customer_debit_notes.debit_note_date')->limit(50)
            ->get(['customer_debit_notes.*', 'customers.name as customer_name', 'customer_invoices.invoice_number', 'sales_dispatches.dispatch_number as source_dispatch_number']);
        return view('finance.debit-notes.index', compact('invoices', 'notes'));
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'invoice_id' => ['required','integer',Rule::exists('customer_invoices','id')->where(fn ($q) => $q->where('company_id',$companyId)->where('status','posted'))],
            'debit_note_number' => ['required','string','max:80',Rule::unique('customer_debit_notes')->where(fn ($q) => $q->where('company_id',$companyId))],
            'debit_note_date' => ['required','date'],
            'description' => ['required','string','max:255'],
            'amount' => ['required','numeric','gt:0','decimal:0,2'],
        ]);
        DB::transaction(function () use ($data,$companyId,$branchId,$request) {
            $invoice = CustomerInvoice::where('company_id',$companyId)->when($branchId,fn($q)=>$q->where('branch_id',$branchId))
                ->lockForUpdate()->findOrFail($data['invoice_id']);
            abort_unless($invoice->status === 'posted',409,'Debit notes require a posted invoice.');
            abort_unless($invoice->currency === 'PGK',422,'Debit notes currently support PGK invoices only.');
            if ($data['debit_note_date'] < $invoice->invoice_date->toDateString()) {
                throw ValidationException::withMessages(['debit_note_date'=>'Debit note date cannot be earlier than the original invoice date.']);
            }
            $gross = round((float)$data['amount'],2);
            $rate = (float)($invoice->gst_rate ?? 0);
            $net = $rate > 0 ? round($gross / (1 + $rate / 100),2) : $gross;
            $gst = round($gross - $net,2);
            DB::table('customer_debit_notes')->insert([
                'company_id'=>$companyId,'branch_id'=>$invoice->branch_id,'customer_id'=>$invoice->customer_id,
                'customer_invoice_id'=>$invoice->id,'debit_note_number'=>$data['debit_note_number'],
                'debit_note_date'=>$data['debit_note_date'],'description'=>$data['description'],
                'amount'=>$gross,'net_amount'=>$net,'gst_amount'=>$gst,'gst_rate'=>$rate,
                'gst_treatment'=>$invoice->gst_treatment ?? 'out_of_scope','currency'=>'PGK','status'=>'draft',
                'created_by'=>$request->user()->id,'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
        return back()->with('status','Customer debit note saved as a draft. A different finance user must post it.');
    }

    public function cancel(Request $request, int $debitNote)
    {
        CompanyAuthorizer::requirePermission($request,'finance.create');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function() use($debitNote,$companyId,$branchId) {
            $note=DB::table('customer_debit_notes')->where('company_id',$companyId)
                ->when($branchId,fn($q)=>$q->where('branch_id',$branchId))->lockForUpdate()->find($debitNote);
            abort_unless($note && $note->status==='draft',409,'Only draft debit notes can be cancelled.');
            abort_if($note->sales_dispatch_id, 409, 'A debit note generated by a completed dispatch cannot be cancelled; reconcile it with an authorised credit note.');
            DB::table('customer_debit_notes')->where('id',$note->id)->update(['status'=>'cancelled','updated_at'=>now()]);
        });
        return back()->with('status','Draft customer debit note cancelled.');
    }

    public function post(Request $request, int $debitNote)
    {
        CompanyAuthorizer::requirePermission($request,'finance.post');
        $companyId=CompanyAuthorizer::activeCompanyId($request);
        $branchId=CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function() use($debitNote,$companyId,$branchId,$request) {
            $note=DB::table('customer_debit_notes')->where('company_id',$companyId)
                ->when($branchId,fn($q)=>$q->where('branch_id',$branchId))->lockForUpdate()->find($debitNote);
            abort_unless($note && $note->status==='draft',409,'Only draft debit notes can be posted.');
            abort_if((int)$note->created_by===(int)$request->user()->id,403,'The debit note creator cannot post their own debit note.');
            $invoice=CustomerInvoice::where('company_id',$companyId)->lockForUpdate()->findOrFail($note->customer_invoice_id);
            abort_unless($invoice->status==='posted' && (int)$invoice->customer_id===(int)$note->customer_id,409,'Debit note must reference a posted invoice for the same customer.');
            abort_unless((int)($invoice->branch_id??0)===(int)($note->branch_id??0),409,'Debit note and invoice branch attribution must match.');
            if ($note->sales_dispatch_id) {
                $sourceDispatch = DB::table('sales_dispatches')->where('id', $note->sales_dispatch_id)
                    ->where('company_id', $companyId)->where('sales_order_id', $invoice->sales_order_id)
                    ->whereIn('status', ['dispatched', 'delivered'])->first();
                abort_unless($sourceDispatch, 409, 'The source dispatch is not a completed delivery for this invoice.');
            }
            abort_unless($invoice->currency==='PGK' && $note->currency==='PGK',422,'Debit notes currently support PGK only.');
            if (abs(round((float)$note->net_amount+(float)$note->gst_amount,2)-(float)$note->amount)>0.009 ||
                abs((float)$note->gst_rate-(float)($invoice->gst_rate??0))>0.009 ||
                ($note->gst_treatment??'out_of_scope')!==($invoice->gst_treatment??'out_of_scope')) {
                throw ValidationException::withMessages(['debit_note'=>'Debit note GST values must reconcile and match the source invoice tax treatment.']);
            }
            $ar=Account::where('company_id',$companyId)->where('account_code','1100')->firstOrFail();
            $incomeAccount = $note->sales_dispatch_id
                ? Account::where('company_id', $companyId)->findOrFail($invoice->revenue_account_id)
                : Account::where('company_id', $companyId)->where('account_code', '4100')->firstOrFail();
            abort_unless($ar->account_type==='asset' && $ar->normal_balance==='debit',422,'AR control account 1100 must be a debit-normal asset.');
            abort_unless($incomeAccount->account_type==='income' && $incomeAccount->normal_balance==='credit',422,'The credit income account must be a credit-normal income account.');
            $journal=JournalEntry::create([
                'company_id'=>$companyId,'branch_id'=>$note->branch_id,
                'journal_number'=>'JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date'=>$note->debit_note_date,'source'=>'customer_debit_note','status'=>'posted',
                'description'=>'Customer debit note '.$note->debit_note_number.' · '.$note->description,
                'created_by'=>$note->created_by,'posted_by'=>$request->user()->id,'posted_at'=>now(),
            ]);
            JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$ar->id,'description'=>'Increase customer receivable '.$note->debit_note_number,'debit'=>$note->amount,'credit'=>0]);
            JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$incomeAccount->id,'description'=>($note->sales_dispatch_id ? 'Additional dispatched sales ' : 'Additional customer charge ').$note->debit_note_number,'debit'=>0,'credit'=>$note->net_amount]);
            if ((float)$note->gst_amount>0) {
                $output=Account::where('company_id',$companyId)->where('account_code','2100')->firstOrFail();
                abort_unless($output->account_type==='liability' && $output->normal_balance==='credit',422,'GST output account 2100 must be a credit-normal liability.');
                JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$output->id,'description'=>'Output GST on debit note '.$note->debit_note_number,'debit'=>0,'credit'=>$note->gst_amount]);
            }
            DB::table('customer_debit_notes')->where('id',$note->id)->update([
                'status'=>'posted','journal_entry_id'=>$journal->id,'posted_by'=>$request->user()->id,
                'posted_at'=>now(),'updated_at'=>now(),
            ]);
        });
        return back()->with('status','Customer debit note posted to accounts receivable, other income and output GST.');
    }
}
