<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Customer;
use App\Models\CustomerCreditNote;
use App\Models\CustomerInvoice;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptAllocation;
use App\Models\CustomerRefund;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerReceiptController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        $invoices = CustomerInvoice::query()
            ->with('customer')
            ->where('company_id', $companyId)
            ->where('status', 'posted')
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->select('customer_invoices.*')
            ->selectSub(function ($query) {
                $query->from('customer_receipt_allocations')
                    ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
                    ->whereColumn('customer_receipt_allocations.customer_invoice_id', 'customer_invoices.id')
                    ->whereIn('customer_receipts.status', ['draft', 'posted'])
                    ->whereColumn('customer_receipts.company_id', 'customer_invoices.company_id')
                    ->selectRaw('COALESCE(SUM(customer_receipt_allocations.amount), 0)');
            }, 'amount_paid')
            ->selectSub(function ($query) use ($companyId) {
                $query->from('customer_credit_notes')
                    ->whereColumn('customer_credit_notes.customer_invoice_id', 'customer_invoices.id')
                    ->whereIn('customer_credit_notes.status', ['draft', 'posted'])
                    ->where('customer_credit_notes.company_id', $companyId)
                    ->selectRaw('COALESCE(SUM(customer_credit_notes.amount), 0)');
            }, 'amount_credited')
            ->selectSub(function ($query) {
                $query->from('customer_gst_withholding_certificates')
                    ->whereColumn('customer_gst_withholding_certificates.customer_invoice_id', 'customer_invoices.id')
                    ->where('customer_gst_withholding_certificates.status', 'verified')
                    ->selectRaw('COALESCE(SUM(customer_gst_withholding_certificates.withheld_amount), 0)');
            }, 'amount_withheld')
            ->orderBy('due_date')
            ->get()
            ->filter(fn ($invoice) => round((float) $invoice->amount - (float) $invoice->amount_paid - (float) $invoice->amount_credited - (float) $invoice->amount_withheld, 2) > 0);

        $receipts = CustomerReceipt::with(['customer', 'bankAccount', 'allocations.invoice'])
            ->where('company_id', $companyId)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->latest('receipt_date')->limit(40)->get();

        return view('finance.receipts.index', [
            'customers' => Customer::where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('company_id', $companyId)->where('is_active', true)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))->orderBy('name')->get(),
            'invoices' => $invoices,
            'approvedFxRates' => DB::table('foreign_exchange_rates')->where('company_id',$companyId)->where('status','approved')->where('base_currency','PGK')->orderBy('quote_currency')->orderByDesc('effective_date')->get()->groupBy('quote_currency')->map(fn($rows)=>$rows->first())->values(),
            'receipts' => $receipts,
            'branches' => DB::table('branches')->where('company_id', $companyId)->where('is_active', true)->orderBy('name')->get(),
            'assignedBranchId' => $branchId,
        ]);
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('is_active', true))],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('is_active', true))],
            'bank_account_id' => ['required', 'integer', Rule::exists('bank_accounts', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('is_active', true))],
            'receipt_number' => ['required', 'string', 'max:80', Rule::unique('customer_receipts')->where(fn ($query) => $query->where('company_id', $companyId))],
            'receipt_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['nullable','string','size:3','regex:/^[A-Za-z]{3}$/'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'integer', 'distinct'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'],
        ]);

        $assignedBranch = CompanyAuthorizer::activeBranchId($request);
        $requestedBranch = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        if ($assignedBranch !== null && $requestedBranch !== null && $requestedBranch !== $assignedBranch) {
            abort(403, 'You cannot create a receipt for another branch.');
        }

        DB::transaction(function () use ($data, $companyId, $request, $assignedBranch, $requestedBranch) {
            $bank = BankAccount::where('company_id', $companyId)
                ->when($assignedBranch, fn ($query) => $query->where('branch_id', $assignedBranch))
                ->lockForUpdate()->findOrFail($data['bank_account_id']);
            $branchId = $assignedBranch ?? $requestedBranch ?? $bank->branch_id;
            $currency = strtoupper($data['currency'] ?? 'PGK');
            if ($bank->currency !== 'PGK') throw ValidationException::withMessages(['bank_account_id' => 'The linked bank ledger must be denominated in PGK.']);
            $rate = 1.0; $rateId = null;
            if ($currency !== 'PGK') {
                $fx = DB::table('foreign_exchange_rates')->where('company_id',$companyId)->where('base_currency','PGK')
                    ->where('quote_currency',$currency)->where('status','approved')->whereDate('effective_date','<=',$data['receipt_date'])
                    ->orderByDesc('effective_date')->first();
                if (!$fx) throw ValidationException::withMessages(['currency'=>'No independently approved exchange rate exists for this currency on the receipt date.']);
                $rate=(float)$fx->rate; $rateId=(int)$fx->id;
            }
            $foreignAmount=round((float)$data['amount'],2);
            $baseAmount=round($foreignAmount*$rate,2);
            if ($requestedBranch !== null && $bank->branch_id !== $requestedBranch) {
                throw ValidationException::withMessages(['bank_account_id' => 'The selected bank account must belong to the receipt branch.']);
            }
            if ($assignedBranch !== null && $bank->branch_id !== $assignedBranch) {
                throw ValidationException::withMessages(['bank_account_id' => 'The selected bank account is not assigned to your branch.']);
            }

            $receipt = CustomerReceipt::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'customer_id' => $data['customer_id'],
                'bank_account_id' => $bank->id,
                'receipt_number' => $data['receipt_number'],
                'receipt_date' => $data['receipt_date'],
                'reference' => $data['reference'] ?? null,
                'description' => $data['description'],
                'amount' => $baseAmount,
                'currency' => $currency,
                'currency_amount' => $foreignAmount,
                'exchange_rate' => $rate,
                'fx_rate_id' => $rateId,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);

            $allocationTotal = 0.0;
            foreach ($data['allocations'] ?? [] as $allocation) {
                $amount = round((float) ($allocation['amount'] ?? 0), 2);
                if ($amount <= 0) { continue; }
                $invoice = CustomerInvoice::where('company_id', $companyId)
                    ->where('customer_id', $data['customer_id'])
                    ->where('status', 'posted')
                    ->when($branchId, fn ($query) => $query->where('branch_id', $branchId), fn ($query) => $query->whereNull('branch_id'))
                    ->lockForUpdate()->findOrFail($allocation['invoice_id']);
                if ($invoice->currency !== $currency) throw ValidationException::withMessages(['allocations' => 'Receipt and invoice currencies must match for allocation.']);
                $foreignAllocation = round((float)($allocation['amount'] ?? 0),2);
                $invoiceRate = (float)($invoice->exchange_rate ?? 1);
                $invoiceBaseAllocation = round($foreignAllocation*$invoiceRate,2);
                $receiptBaseAllocation = round($foreignAllocation*$rate,2);
                $reservedReceipts = (float) DB::table('customer_receipt_allocations')
                    ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
                    ->where('customer_receipt_allocations.customer_invoice_id', $invoice->id)
                    ->where('customer_receipts.company_id', $companyId)
                    ->whereIn('customer_receipts.status', ['draft', 'posted'])
                    ->sum('customer_receipt_allocations.amount');
                $reservedCredits = (float) CustomerCreditNote::where('company_id', $companyId)
                    ->where('customer_invoice_id', $invoice->id)->whereIn('status', ['draft', 'posted'])->sum('amount');
                $outstanding = round((float) $invoice->amount - $reservedReceipts - $reservedCredits, 2);
                if ($invoiceBaseAllocation > $outstanding + 0.009) {
                    throw ValidationException::withMessages(['allocations' => 'Receipt allocation exceeds the invoice balance remaining after existing receipt and credit-note drafts.']);
                }
                $allocationTotal += $receiptBaseAllocation;
                CustomerReceiptAllocation::create([
                    'customer_receipt_id' => $receipt->id,
                    'customer_invoice_id' => $invoice->id,
                    'amount' => $invoiceBaseAllocation,
                    'currency_amount' => $foreignAllocation,
                    'receipt_base_amount' => $receiptBaseAllocation,
                    'fx_difference' => round($receiptBaseAllocation-$invoiceBaseAllocation,2),
                ]);
            }

            if (round($allocationTotal, 2) - (float) $receipt->amount > 0.009) {
                throw ValidationException::withMessages(['allocations' => 'Allocated amounts cannot exceed the receipt total.']);
            }
        });

        return back()->with('status', 'Customer receipt saved as a draft. Another finance user must post it.');
    }

    public function cancel(Request $request, int $receipt)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($receipt, $companyId, $branchId) {
            $document = CustomerReceipt::where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($receipt);
            abort_unless($document->status === 'draft', 409, 'Only draft customer receipts can be cancelled.');
            $document->update(['status' => 'cancelled']);
        });
        return back()->with('status', 'Draft customer receipt cancelled; its invoice allocations have been released.');
    }

    public function post(Request $request, int $receipt)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        DB::transaction(function () use ($receipt, $companyId, $branchId, $request) {
            $document = CustomerReceipt::where('company_id', $companyId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($receipt);
            abort_unless($document->status === 'draft', 409, 'Only draft customer receipts can be posted.');
            abort_if((int) $document->created_by === (int) $request->user()->id, 403, 'The receipt creator cannot post their own receipt.');

            $bank = BankAccount::where('company_id', $companyId)->where('is_active', true)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($document->bank_account_id);
            if ($bank->currency !== 'PGK') throw ValidationException::withMessages(['bank_account_id' => 'The linked bank ledger must be denominated in PGK.']);
            $allocations = CustomerReceiptAllocation::where('customer_receipt_id', $document->id)->lockForUpdate()->get();
            $allocated = round((float) $allocations->sum('amount'), 2);
            $allocatedCashBase = round((float) $allocations->sum('receipt_base_amount'), 2);
            if ($allocatedCashBase - (float) $document->amount > 0.009) {
                throw ValidationException::withMessages(['receipt' => 'Allocated value exceeds the receipt total.']);
            }

            foreach ($allocations as $allocation) {
                $invoice = CustomerInvoice::where('company_id', $companyId)->lockForUpdate()->findOrFail($allocation->customer_invoice_id);
                abort_unless($invoice->currency === $document->currency, 422, 'Receipt and invoice currencies must match for allocation.');
                abort_unless($invoice->status === 'posted' && (int) $invoice->customer_id === (int) $document->customer_id, 409, 'A receipt can only be allocated to posted invoices belonging to the same customer.');
                if ((int) ($invoice->branch_id ?? 0) !== (int) ($document->branch_id ?? 0)) {
                    throw ValidationException::withMessages(['allocations' => 'Receipt and invoice branch attribution must match.']);
                }
                $alreadyPaid = (float) DB::table('customer_receipt_allocations')
                    ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
                    ->where('customer_receipt_allocations.customer_invoice_id', $invoice->id)
                    ->where('customer_receipts.status', 'posted')
                    ->where('customer_receipts.id', '!=', $document->id)
                    ->where('customer_receipts.company_id', $companyId)
                    ->sum('customer_receipt_allocations.amount');
                $alreadyCredited = (float) CustomerCreditNote::where('company_id', $companyId)
                    ->where('customer_invoice_id', $invoice->id)->whereIn('status', ['draft', 'posted'])->sum('amount');
                $outstanding = round((float) $invoice->amount - $alreadyPaid - $alreadyCredited, 2);
                if ((float) $allocation->amount > $outstanding + 0.009) {
                    throw ValidationException::withMessages(['allocations' => "Allocation exceeds the outstanding balance of invoice {$invoice->invoice_number} (K".number_format(max(0, $outstanding), 2).")."]);
                }
            }

            $ar = Account::firstOrCreate(
                ['company_id' => $companyId, 'account_code' => '1100'],
                ['name' => 'Accounts receivable', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => true, 'is_active' => true]
            );
            if ($ar->account_type !== 'asset' || $ar->normal_balance !== 'debit') {
                throw ValidationException::withMessages(['receipt' => 'Chart account 1100 must be a debit-normal asset account.']);
            }
            $bankLedger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
            if ($bankLedger->account_type !== 'asset' || $ar->account_type !== 'asset') {
                throw ValidationException::withMessages(['receipt' => 'The bank ledger and accounts receivable control accounts must both be asset accounts.']);
            }
            if ($bank->branch_id !== $document->branch_id) {
                throw ValidationException::withMessages(['receipt' => 'The receipt branch no longer matches the selected bank account.']);
            }
            $advances = Account::firstOrCreate(
                ['company_id' => $companyId, 'account_code' => '2500'],
                ['name' => 'Customer deposits and advances', 'account_type' => 'liability', 'normal_balance' => 'credit', 'is_control_account' => true, 'is_active' => true]
            );
            if ($advances->account_type !== 'liability' || $advances->normal_balance !== 'credit') {
                throw ValidationException::withMessages(['receipt' => 'Chart account 2500 must be a credit-normal liability account.']);
            }

            $unallocated = round((float) $document->amount - $allocatedCashBase, 2);
            $fxDifference = round((float) $allocations->sum('fx_difference'), 2);
            $journal = JournalEntry::create([
                'company_id' => $companyId,
                'branch_id' => $document->branch_id,
                'journal_number' => 'JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date' => $document->receipt_date,
                'source' => 'customer_receipt',
                'status' => 'posted',
                'description' => 'Customer receipt '.$document->receipt_number.' · '.$document->description,
                'created_by' => $document->created_by,
                'posted_by' => $request->user()->id,
                'posted_at' => now(),
            ]);
            JournalLine::create([
                'journal_entry_id' => $journal->id, 'account_id' => $bankLedger->id,
                'description' => $document->description, 'debit' => $document->amount, 'credit' => 0,
            ]);
            if ($allocated > 0) {
                JournalLine::create([
                    'journal_entry_id' => $journal->id, 'account_id' => $ar->id,
                    'description' => 'Settlement of customer invoices at original carrying values', 'debit' => 0, 'credit' => $allocated,
                ]);
            }
            if ($fxDifference > 0) {
                $gain = Account::firstOrCreate(['company_id'=>$companyId,'account_code'=>'7100'],['name'=>'Realized foreign exchange gain','account_type'=>'income','normal_balance'=>'credit','is_control_account'=>false,'is_active'=>true]);
                if ($gain->account_type !== 'income' || $gain->normal_balance !== 'credit') throw ValidationException::withMessages(['receipt'=>'Account 7100 must be a credit-normal income account.']);
                JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$gain->id,'description'=>'Realized foreign exchange gain','debit'=>0,'credit'=>$fxDifference]);
            } elseif ($fxDifference < 0) {
                $loss = Account::firstOrCreate(['company_id'=>$companyId,'account_code'=>'7200'],['name'=>'Realized foreign exchange loss','account_type'=>'expense','normal_balance'=>'debit','is_control_account'=>false,'is_active'=>true]);
                if ($loss->account_type !== 'expense' || $loss->normal_balance !== 'debit') throw ValidationException::withMessages(['receipt'=>'Account 7200 must be a debit-normal expense account.']);
                JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$loss->id,'description'=>'Realized foreign exchange loss','debit'=>abs($fxDifference),'credit'=>0]);
            }
            if ($unallocated > 0) {
                JournalLine::create([
                    'journal_entry_id' => $journal->id, 'account_id' => $advances->id,
                    'description' => 'Unallocated customer deposit', 'debit' => 0, 'credit' => $unallocated,
                ]);
            }
            BankTransaction::create([
                'company_id' => $companyId,
                'branch_id' => $document->branch_id,
                'bank_account_id' => $bank->id,
                'journal_entry_id' => $journal->id,
                'transaction_date' => $document->receipt_date,
                'reference' => $document->reference,
                'description' => 'Customer receipt '.$document->receipt_number.' · '.$document->description,
                'direction' => 'in',
                'amount' => $document->amount,
                'is_reconciled' => false,
                'created_by' => $document->created_by,
            ]);

            $document->update([
                'status' => 'posted',
                'journal_entry_id' => $journal->id,
                'posted_by' => $request->user()->id,
                'posted_at' => now(),
            ]);
        });

        return back()->with('status', 'Customer receipt posted to the bank and accounts receivable ledger.');
    }


    public function allocateAdvance(Request $request, int $receipt)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'invoice_id' => ['required','integer',Rule::exists('customer_invoices','id')->where(fn($q)=>$q->where('company_id',$companyId)->where('status','posted'))],
            'amount' => ['required','numeric','gt:0'],
            'allocation_date' => ['required','date'],
            'description' => ['nullable','string','max:255'],
        ]);

        DB::transaction(function () use ($receipt,$companyId,$branchId,$request,$data) {
            $document = CustomerReceipt::where('company_id',$companyId)
                ->when($branchId,fn($q)=>$q->where('branch_id',$branchId))->lockForUpdate()->findOrFail($receipt);
            abort_unless($document->status === 'posted',409,'Only posted customer receipts can fund an advance allocation.');
            abort_if((int)$document->created_by === (int)$request->user()->id,403,'The receipt creator cannot allocate its posted advance.');
            if ($data['allocation_date'] < $document->receipt_date->toDateString()) {
                throw ValidationException::withMessages(['allocation_date'=>'Allocation date cannot be earlier than the original receipt date.']);
            }
            $invoice = CustomerInvoice::where('company_id',$companyId)->where('customer_id',$document->customer_id)
                ->where('status','posted')->when($branchId,fn($q)=>$q->where('branch_id',$branchId))
                ->lockForUpdate()->findOrFail($data['invoice_id']);
            abort_unless((int)($invoice->branch_id ?? 0) === (int)($document->branch_id ?? 0),422,'Receipt and invoice branch attribution must match.');
            abort_unless($invoice->currency === $document->currency,422,'Receipt and invoice currencies must match for advance allocation.');
            if ($data['allocation_date'] < $invoice->invoice_date->toDateString()) {
                throw ValidationException::withMessages(['allocation_date'=>'Advance allocation date cannot be earlier than the invoice date.']);
            }

            $receiptRate = (float)($document->exchange_rate ?: 1);
            $invoiceRate = (float)($invoice->exchange_rate ?: 1);
            $existingAllocations = CustomerReceiptAllocation::where('customer_receipt_id',$document->id)->get();
            $allocatedForeign = (float)$existingAllocations->sum(fn($allocation) => (float)$allocation->currency_amount > 0
                ? (float)$allocation->currency_amount
                : round((float)$allocation->amount / $receiptRate,2));
            $foreignAvailable = round((float)($document->currency_amount ?: $document->amount / $receiptRate) - $allocatedForeign,2);
            $refundBase = (float)CustomerRefund::where('company_id',$companyId)->where('customer_receipt_id',$document->id)
                ->whereIn('status',['draft','posted'])->sum('amount');
            $foreignAvailable = round($foreignAvailable - ($refundBase / $receiptRate),2);
            $foreignAmount = round((float)$data['amount'],2);
            if ($foreignAmount > $foreignAvailable + 0.009) {
                throw ValidationException::withMessages(['amount'=>'Allocation exceeds the unallocated balance of this customer advance.']);
            }

            $invoiceBaseAmount = round($foreignAmount * $invoiceRate,2);
            $receiptBaseAmount = round($foreignAmount * $receiptRate,2);
            $paid = (float)DB::table('customer_receipt_allocations')
                ->join('customer_receipts','customer_receipts.id','=','customer_receipt_allocations.customer_receipt_id')
                ->where('customer_receipt_allocations.customer_invoice_id',$invoice->id)
                ->where('customer_receipts.company_id',$companyId)->whereIn('customer_receipts.status',['draft','posted'])
                ->sum('customer_receipt_allocations.amount');
            $credits = (float)CustomerCreditNote::where('company_id',$companyId)->where('customer_invoice_id',$invoice->id)
                ->whereIn('status',['draft','posted'])->sum('amount');
            $outstanding = round((float)$invoice->amount - $paid - $credits,2);
            if ($invoiceBaseAmount > $outstanding + 0.009) {
                throw ValidationException::withMessages(['amount'=>'Advance allocation exceeds the invoice balance remaining after receipts and credit notes.']);
            }

            $advances = Account::where('company_id',$companyId)->where('account_code','2500')->firstOrFail();
            $ar = Account::where('company_id',$companyId)->where('account_code','1100')->firstOrFail();
            abort_unless($advances->account_type === 'liability' && $advances->normal_balance === 'credit',422,'Customer deposits account 2500 must be a credit-normal liability.');
            abort_unless($ar->account_type === 'asset' && $ar->normal_balance === 'debit',422,'AR control account 1100 must be a debit-normal asset.');

            $difference = round($receiptBaseAmount - $invoiceBaseAmount,2);
            $journal = JournalEntry::create([
                'company_id'=>$companyId,'branch_id'=>$document->branch_id,
                'journal_number'=>'JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date'=>$data['allocation_date'],'source'=>'customer_receipt_advance_allocation','status'=>'posted',
                'description'=>'Apply customer advance '.$document->receipt_number.' to invoice '.$invoice->invoice_number.' · '.($data['description'] ?? 'Advance allocation'),
                'created_by'=>$document->created_by,'posted_by'=>$request->user()->id,'posted_at'=>now(),
            ]);
            JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$advances->id,'description'=>'Release customer advance','debit'=>$receiptBaseAmount,'credit'=>0]);
            JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$ar->id,'description'=>'Settle customer invoice','debit'=>0,'credit'=>$invoiceBaseAmount]);
            if ($difference > 0) {
                $gain = Account::firstOrCreate(['company_id'=>$companyId,'account_code'=>'7100'],['name'=>'Realized foreign exchange gain','account_type'=>'income','normal_balance'=>'credit','is_control_account'=>false,'is_active'=>true]);
                abort_unless($gain->account_type === 'income' && $gain->normal_balance === 'credit',422,'FX gain account 7100 must be credit-normal income.');
                JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$gain->id,'description'=>'Realized FX gain on customer advance allocation','debit'=>0,'credit'=>$difference]);
            } elseif ($difference < 0) {
                $loss = Account::firstOrCreate(['company_id'=>$companyId,'account_code'=>'7200'],['name'=>'Realized foreign exchange loss','account_type'=>'expense','normal_balance'=>'debit','is_control_account'=>false,'is_active'=>true]);
                abort_unless($loss->account_type === 'expense' && $loss->normal_balance === 'debit',422,'FX loss account 7200 must be debit-normal expense.');
                JournalLine::create(['journal_entry_id'=>$journal->id,'account_id'=>$loss->id,'description'=>'Realized FX loss on customer advance allocation','debit'=>abs($difference),'credit'=>0]);
            }

            CustomerReceiptAllocation::create([
                'customer_receipt_id'=>$document->id,'customer_invoice_id'=>$invoice->id,
                'amount'=>$invoiceBaseAmount,'currency_amount'=>$foreignAmount,'receipt_base_amount'=>$receiptBaseAmount,
                'fx_difference'=>$difference,'settlement_journal_entry_id'=>$journal->id,'settled_at'=>now(),
            ]);
        });

        return back()->with('status','Customer advance allocated to the invoice with a separate FX settlement journal.');
    }

    public function reverse(Request $request, int $receipt)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate(['reversal_reason'=>['required','string','min:8','max:500']]);

        DB::transaction(function () use ($receipt,$companyId,$branchId,$request,$data) {
            $document = CustomerReceipt::where('company_id',$companyId)
                ->when($branchId,fn($q)=>$q->where('branch_id',$branchId))->lockForUpdate()->findOrFail($receipt);
            abort_unless($document->status === 'posted',409,'Only posted customer receipts can be reversed.');
            abort_if((int)$document->created_by === (int)$request->user()->id,403,'The receipt creator cannot reverse their own receipt.');
            abort_unless($document->journal_entry_id,409,'The receipt has no posted source journal.');
            $bankTransaction = BankTransaction::where('company_id',$companyId)->where('journal_entry_id',$document->journal_entry_id)->lockForUpdate()->firstOrFail();
            abort_if($bankTransaction->is_reconciled,409,'The receipt is already bank-reconciled. Resolve the reconciliation before reversing it.');
            if (CustomerRefund::where('company_id',$companyId)->where('customer_receipt_id',$document->id)->whereIn('status',['draft','posted'])->exists()) {
                throw ValidationException::withMessages(['reversal_reason'=>'Cancel or reverse the linked customer refund before reversing this receipt.']);
            }

            $allocations = CustomerReceiptAllocation::where('customer_receipt_id',$document->id)->get();
            $invoiceIds = $allocations->pluck('customer_invoice_id')->unique()->values();
            if ($invoiceIds->isNotEmpty()) {
                $otherSettlements = DB::table('customer_receipt_allocations')->join('customer_receipts','customer_receipts.id','=','customer_receipt_allocations.customer_receipt_id')
                    ->whereIn('customer_receipt_allocations.customer_invoice_id',$invoiceIds)->where('customer_receipts.company_id',$companyId)
                    ->where('customer_receipts.status','posted')->where('customer_receipts.id','!=',$document->id)->exists();
                $creditsExist = CustomerCreditNote::where('company_id',$companyId)->whereIn('customer_invoice_id',$invoiceIds)->whereIn('status',['draft','posted'])->exists();
                if ($otherSettlements || $creditsExist) {
                    throw ValidationException::withMessages(['reversal_reason'=>'This receipt has downstream invoice activity. Reverse or resolve later settlements and credit notes first.']);
                }
            }

            $journalIds = collect([$document->journal_entry_id])
                ->merge($allocations->pluck('settlement_journal_entry_id')->filter())
                ->unique()->values();
            $sourceLines = DB::table('journal_lines')->join('journal_entries','journal_entries.id','=','journal_lines.journal_entry_id')
                ->whereIn('journal_lines.journal_entry_id',$journalIds)->where('journal_entries.company_id',$companyId)
                ->select('journal_lines.account_id',DB::raw('SUM(journal_lines.debit) as debit_total'),DB::raw('SUM(journal_lines.credit) as credit_total'))
                ->groupBy('journal_lines.account_id')->get();
            abort_if($sourceLines->isEmpty(),409,'No source journal lines were found to reverse.');
            $reversal = JournalEntry::create([
                'company_id'=>$companyId,'branch_id'=>$document->branch_id,
                'journal_number'=>'JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date'=>now()->toDateString(),'source'=>'customer_receipt_reversal','status'=>'posted',
                'description'=>'Reversal of customer receipt '.$document->receipt_number.' · '.$data['reversal_reason'],
                'created_by'=>$document->created_by,'posted_by'=>$request->user()->id,'posted_at'=>now(),
            ]);
            foreach ($sourceLines as $line) {
                $debit=(float)$line->credit_total;
                $credit=(float)$line->debit_total;
                if (round($debit,2)===0.0 && round($credit,2)===0.0) continue;
                JournalLine::create(['journal_entry_id'=>$reversal->id,'account_id'=>$line->account_id,
                    'description'=>'Reversal · '.$document->receipt_number,'debit'=>$debit,'credit'=>$credit]);
            }
            BankTransaction::create([
                'company_id'=>$companyId,'branch_id'=>$document->branch_id,'bank_account_id'=>$bankTransaction->bank_account_id,
                'journal_entry_id'=>$reversal->id,'transaction_date'=>now()->toDateString(),
                'reference'=>'REV-'.$document->receipt_number,'description'=>'Reversal of receipt '.$document->receipt_number,
                'direction'=>'out','amount'=>$document->amount,'is_reconciled'=>false,'created_by'=>$request->user()->id,
            ]);
            $document->update(['status'=>'reversed','reversal_journal_entry_id'=>$reversal->id,
                'reversed_by'=>$request->user()->id,'reversed_at'=>now(),'reversal_reason'=>$data['reversal_reason']]);
        });

        return back()->with('status','Customer receipt and its advance-allocation journals were reversed with a linked bank outflow.');
    }

}
