<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\CustomerInvoice;
use App\Models\CustomerReceipt;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Warehouse;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosSessionController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $sessions = DB::table('pos_sessions')
            ->join('users as cashiers', 'cashiers.id', '=', 'pos_sessions.opened_by')
            ->join('branches', 'branches.id', '=', 'pos_sessions.branch_id')
            ->join('warehouses', 'warehouses.id', '=', 'pos_sessions.warehouse_id')
            ->join('bank_accounts', 'bank_accounts.id', '=', 'pos_sessions.cash_bank_account_id')
            ->where('pos_sessions.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('pos_sessions.branch_id', $branchId))
            ->select('pos_sessions.*', 'cashiers.name as cashier_name', 'branches.name as branch_name', 'warehouses.name as warehouse_name', 'bank_accounts.name as cash_account_name')
            ->orderByDesc('pos_sessions.opened_at')->limit(40)->get();
        $openSessions = $sessions->where('status', 'open')->count();

        $transactions = DB::table('pos_transactions')
            ->join('pos_sessions', 'pos_sessions.id', '=', 'pos_transactions.pos_session_id')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'pos_transactions.customer_invoice_id')
            ->join('customers', 'customers.id', '=', 'pos_transactions.customer_id')
            ->where('pos_transactions.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('pos_transactions.branch_id', $branchId))
            ->select('pos_transactions.*', 'pos_sessions.session_number', 'pos_sessions.status as session_status',
                'customer_invoices.invoice_number', 'customers.name as customer_name')
            ->orderByDesc('pos_transactions.created_at')->limit(60)->get();

        $refundNotes = DB::table('customer_credit_notes as notes')
            ->join('customer_invoices as invoices', 'invoices.id', '=', 'notes.customer_invoice_id')
            ->join('customers', 'customers.id', '=', 'notes.customer_id')
            ->where('notes.company_id', $companyId)->where('notes.status', 'posted')
            ->whereNotNull('notes.source_sales_return_id')->where('notes.deposit_amount', '>', 0)
            ->when($branchId, fn ($q) => $q->where('notes.branch_id', $branchId))
            ->select('notes.id', 'notes.credit_note_number', 'notes.deposit_amount', 'invoices.invoice_number', 'customers.name as customer_name')
            ->selectSub(function ($q) {
                $q->from('pos_refunds')->whereColumn('pos_refunds.customer_credit_note_id', 'notes.id')
                    ->whereIn('pos_refunds.status', ['draft', 'posted'])->selectRaw('COALESCE(SUM(pos_refunds.amount),0)');
            }, 'reserved_amount')->orderByDesc('notes.credit_note_date')->limit(100)->get()
            ->filter(fn ($note) => round((float) $note->deposit_amount - (float) $note->reserved_amount, 2) > 0)->values();

        $refunds = DB::table('pos_refunds')
            ->join('pos_sessions', 'pos_sessions.id', '=', 'pos_refunds.pos_session_id')
            ->join('customer_credit_notes', 'customer_credit_notes.id', '=', 'pos_refunds.customer_credit_note_id')
            ->join('users as creators', 'creators.id', '=', 'pos_refunds.created_by')
            ->where('pos_refunds.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('pos_refunds.branch_id', $branchId))
            ->select('pos_refunds.*', 'pos_sessions.session_number', 'customer_credit_notes.credit_note_number', 'creators.name as creator_name')
            ->orderByDesc('pos_refunds.created_at')->limit(50)->get();

        $voids = DB::table('pos_voids')
            ->join('pos_sessions', 'pos_sessions.id', '=', 'pos_voids.pos_session_id')
            ->join('pos_transactions', 'pos_transactions.id', '=', 'pos_voids.pos_transaction_id')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'pos_voids.customer_invoice_id')
            ->join('users as creators', 'creators.id', '=', 'pos_voids.created_by')
            ->where('pos_voids.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('pos_voids.branch_id', $branchId))
            ->select('pos_voids.*', 'pos_sessions.session_number', 'pos_transactions.transaction_number',
                'customer_invoices.invoice_number', 'creators.name as creator_name')
            ->orderByDesc('pos_voids.created_at')->limit(50)->get();

        $eftposTransactions = DB::table('pos_transactions')
            ->join('pos_sessions', 'pos_sessions.id', '=', 'pos_transactions.pos_session_id')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'pos_transactions.customer_invoice_id')
            ->join('customers', 'customers.id', '=', 'pos_transactions.customer_id')
            ->where('pos_transactions.company_id', $companyId)->where('pos_transactions.payment_method', 'eftpos')
            ->where('pos_transactions.status', 'posted')
            ->where(function ($q) { $q->whereNull('pos_transactions.eftpos_provider_status')->orWhereNotIn('pos_transactions.eftpos_provider_status', ['declined', 'reversed', 'reversed_after_settlement']); })
            ->when($branchId, fn ($q) => $q->where('pos_transactions.branch_id', $branchId))
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('pos_eftpos_settlement_lines as settlement_lines')
                    ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'settlement_lines.pos_eftpos_settlement_id')
                    ->whereColumn('settlement_lines.pos_transaction_id', 'pos_transactions.id')
                    ->whereIn('settlements.status', ['draft', 'posted']);
            })
            ->select('pos_transactions.*', 'pos_sessions.session_number', 'customer_invoices.invoice_number',
                'customers.name as customer_name')
            ->orderBy('pos_transactions.created_at')->limit(200)->get();

        $eftposSettlements = DB::table('pos_eftpos_settlements as settlements')
            ->join('bank_accounts', 'bank_accounts.id', '=', 'settlements.destination_bank_account_id')
            ->join('users as creators', 'creators.id', '=', 'settlements.created_by')
            ->leftJoin('users as posters', 'posters.id', '=', 'settlements.posted_by')
            ->where('settlements.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('settlements.branch_id', $branchId))
            ->select('settlements.*', 'bank_accounts.name as destination_bank_name',
                'creators.name as creator_name', 'posters.name as poster_name')
            ->orderByDesc('settlements.settlement_date')->orderByDesc('settlements.id')->limit(40)->get();

        $eftposProviderEvents = DB::table('pos_eftpos_provider_events as events')
            ->join('pos_transactions as transactions', 'transactions.id', '=', 'events.pos_transaction_id')
            ->where('transactions.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('transactions.branch_id', $branchId))
            ->select('events.*', 'transactions.transaction_number', 'transactions.eftpos_provider')
            ->orderByDesc('events.received_at')->limit(100)->get();


        $eftposReversalCases = DB::table('pos_eftpos_reversal_cases as cases')
            ->join('pos_transactions as transactions', 'transactions.id', '=', 'cases.pos_transaction_id')
            ->join('users as creators', 'creators.id', '=', 'cases.created_by')
            ->leftJoin('users as posters', 'posters.id', '=', 'cases.posted_by')
            ->where('cases.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('cases.branch_id', $branchId))
            ->select('cases.*', 'transactions.transaction_number', 'creators.name as creator_name', 'posters.name as poster_name')
            ->orderByDesc('cases.created_at')->limit(60)->get();

        return view('sales.pos.index', [
            'sessions' => $sessions,
            'openSessions' => $openSessions,
            'openSessionsList' => $sessions->where('status', 'open')->values(),
            'transactions' => $transactions,
            'refundNotes' => $refundNotes,
            'refunds' => $refunds,
            'voids' => $voids,
            'warehouses' => Warehouse::where('company_id', $companyId)->where('is_active', true)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('company_id', $companyId)->where('is_active', true)
                ->where('code', 'not like', 'EFTPOS-CLEAR-%')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get(),
            'settlementBankAccounts' => BankAccount::where('company_id', $companyId)->where('is_active', true)
                ->where('code', 'not like', 'EFTPOS-CLEAR-%')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('name')->get(),
            'eftposTransactions' => $eftposTransactions,
            'eftposSettlements' => $eftposSettlements,
            'eftposProviderEvents' => $eftposProviderEvents,
            'eftposReversalCases' => $eftposReversalCases,
            'invoices' => CustomerInvoice::with('customer')->where('company_id', $companyId)
                ->where('status', 'posted')->where('currency', 'PGK')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->latest('invoice_date')->limit(50)->get(),
            'assignedBranchId' => $branchId,
        ]);
    }

    public function open(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'cash_bank_account_id' => ['required', 'integer', Rule::exists('bank_accounts', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('is_active', true))],
            'session_number' => ['required', 'string', 'max:80', Rule::unique('pos_sessions')->where(fn ($q) => $q->where('company_id', $companyId))],
            'opening_float' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            $warehouse = Warehouse::where('company_id', $companyId)->where('is_active', true)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($data['warehouse_id']);
            abort_if($warehouse->branch_id === null, 422, 'A POS till must be assigned to a branch warehouse.');
            $bank = BankAccount::where('company_id', $companyId)->where('is_active', true)
                ->where('branch_id', $warehouse->branch_id)->lockForUpdate()->findOrFail($data['cash_bank_account_id']);
            if ($bank->currency !== 'PGK') throw ValidationException::withMessages(['cash_bank_account_id' => 'POS cash drawers currently support PGK only.']);
            $ledger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
            if ($ledger->account_type !== 'asset' || $ledger->normal_balance !== 'debit') {
                throw ValidationException::withMessages(['cash_bank_account_id' => 'The till account must link to a debit-normal asset account.']);
            }
            $alreadyOpen = DB::table('pos_sessions')->where('company_id', $companyId)
                ->where('branch_id', $warehouse->branch_id)->where('opened_by', $request->user()->id)
                ->where('status', 'open')->lockForUpdate()->exists();
            if ($alreadyOpen) throw ValidationException::withMessages(['session_number' => 'This cashier already has an open till session at this branch.']);

            DB::table('pos_sessions')->insert([
                'company_id' => $companyId, 'branch_id' => $warehouse->branch_id,
                'warehouse_id' => $warehouse->id, 'cash_bank_account_id' => $bank->id,
                'session_number' => $data['session_number'], 'status' => 'open',
                'opening_float' => round((float) $data['opening_float'], 2),
                'expected_cash' => round((float) $data['opening_float'], 2),
                'opened_by' => $request->user()->id, 'opened_at' => now(),
                'notes' => $data['notes'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return back()->with('status', 'POS till session opened. Cash sales can now be received against posted customer invoices.');
    }

    public function sale(Request $request, int $session)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.fulfill');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'invoice_id' => ['required', 'integer', Rule::exists('customer_invoices', 'id')->where(fn ($q) => $q->where('company_id', $companyId)->where('status', 'posted'))],
            'transaction_number' => ['required', 'string', 'max:80', Rule::unique('pos_transactions')->where(fn ($q) => $q->where('company_id', $companyId))],
            'payment_method' => ['nullable', Rule::in(['cash', 'eftpos'])],
            'cash_tendered' => ['nullable', 'numeric', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:120'],
            'eftpos_provider' => ['nullable', 'string', 'max:80'],
            'eftpos_terminal_id' => ['nullable', 'string', 'max:80'],
            'eftpos_authorization_code' => ['nullable', 'string', 'max:120'],
        ]);
        $data['payment_method'] = $data['payment_method'] ?? 'cash';
        if ($data['payment_method'] === 'cash' && (!isset($data['cash_tendered']) || (float) $data['cash_tendered'] <= 0)) {
            throw ValidationException::withMessages(['cash_tendered' => 'Enter the cash amount received.']);
        }
        if ($data['payment_method'] === 'eftpos' && (blank($data['eftpos_provider'] ?? null) || blank($data['eftpos_authorization_code'] ?? null))) {
            throw ValidationException::withMessages(['eftpos_authorization_code' => 'Enter the EFTPOS provider and terminal authorization code.']);
        }

        DB::transaction(function () use ($data, $session, $companyId, $branchId, $request) {
            $till = DB::table('pos_sessions')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->find($session);
            abort_unless($till && $till->status === 'open' && (int) $till->opened_by === (int) $request->user()->id, 409, 'Only the cashier who opened an active till can process its sales.');

            $invoice = CustomerInvoice::where('company_id', $companyId)->where('status', 'posted')
                ->where('currency', 'PGK')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->findOrFail($data['invoice_id']);
            abort_unless((int) ($invoice->branch_id ?? 0) === (int) $till->branch_id, 409, 'Invoice and till must belong to the same branch.');
            if (DB::table('pos_transactions')->where('company_id', $companyId)->where('customer_invoice_id', $invoice->id)->where('status', 'posted')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['invoice_id' => 'This invoice already has an active POS transaction.']);
            }
            $allocated = (float) DB::table('customer_receipt_allocations')
                ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
                ->where('customer_receipt_allocations.customer_invoice_id', $invoice->id)
                ->where('customer_receipts.company_id', $companyId)
                ->whereIn('customer_receipts.status', ['draft', 'posted'])
                ->sum('customer_receipt_allocations.amount');
            $credits = (float) DB::table('customer_credit_notes')->where('company_id', $companyId)
                ->where('customer_invoice_id', $invoice->id)->whereIn('status', ['draft', 'posted'])->sum('amount');
            $outstanding = round((float) $invoice->amount - $allocated - $credits, 2);
            if ($outstanding <= 0.009) throw ValidationException::withMessages(['invoice_id' => 'This invoice is already fully settled or credited.']);
            $paymentMethod = $data['payment_method'];
            $tendered = $paymentMethod === 'cash' ? round((float) $data['cash_tendered'], 2) : $outstanding;
            if ($paymentMethod === 'cash' && $tendered + 0.009 < $outstanding) {
                throw ValidationException::withMessages(['cash_tendered' => 'Cash tendered is less than the outstanding invoice amount of K'.number_format($outstanding, 2).'.']);
            }
            $change = $paymentMethod === 'cash' ? round($tendered - $outstanding, 2) : 0.0;
            $bank = $paymentMethod === 'cash'
                ? BankAccount::where('company_id', $companyId)->where('is_active', true)
                    ->where('branch_id', $till->branch_id)->lockForUpdate()->findOrFail($till->cash_bank_account_id)
                : $this->eftposClearingBankAccount($companyId, (int) $till->branch_id);
            abort_unless($bank->currency === 'PGK', 422, 'POS till account must use PGK.');
            $bankLedger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
            $ar = Account::where('company_id', $companyId)->where('account_code', '1100')->firstOrFail();
            abort_unless($bankLedger->account_type === 'asset' && $bankLedger->normal_balance === 'debit', 422, 'Till ledger must be a debit-normal asset.');
            abort_unless($ar->account_type === 'asset' && $ar->normal_balance === 'debit', 422, 'AR control account 1100 must be a debit-normal asset.');

            $receiptNumber = 'POS-RCPT-'.Str::upper(Str::random(12));
            $receipt = CustomerReceipt::create([
                'company_id' => $companyId, 'branch_id' => $till->branch_id,
                'customer_id' => $invoice->customer_id, 'bank_account_id' => $bank->id,
                'receipt_number' => $receiptNumber, 'receipt_date' => now()->toDateString(),
                'reference' => $data['reference'] ?? $data['transaction_number'],
                'description' => 'POS '.$paymentMethod.' sale '.$data['transaction_number'],
                'amount' => $outstanding, 'currency' => 'PGK', 'status' => 'posted',
                'created_by' => $request->user()->id, 'posted_by' => $request->user()->id, 'posted_at' => now(),
            ]);
            DB::table('customer_receipt_allocations')->insert([
                'customer_receipt_id' => $receipt->id, 'customer_invoice_id' => $invoice->id,
                'amount' => $outstanding, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $journal = JournalEntry::create([
                'company_id' => $companyId, 'branch_id' => $till->branch_id,
                'journal_number' => 'POS-JV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date' => now()->toDateString(), 'source' => $paymentMethod === 'cash' ? 'pos_cash_sale' : 'pos_eftpos_sale', 'status' => 'posted',
                'description' => 'POS '.$paymentMethod.' receipt '.$receiptNumber, 'created_by' => $request->user()->id,
                'posted_by' => $request->user()->id, 'posted_at' => now(),
            ]);
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $bankLedger->id, 'description' => 'POS '.$paymentMethod.' receipt', 'debit' => $outstanding, 'credit' => 0]);
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $ar->id, 'description' => 'Settle customer invoice '.$invoice->invoice_number, 'debit' => 0, 'credit' => $outstanding]);
            $receipt->update(['journal_entry_id' => $journal->id]);
            if ($paymentMethod === 'cash') {
                BankTransaction::create([
                    'company_id' => $companyId, 'branch_id' => $till->branch_id, 'bank_account_id' => $bank->id,
                    'journal_entry_id' => $journal->id, 'transaction_date' => now()->toDateString(),
                    'reference' => $data['reference'] ?? $data['transaction_number'],
                    'description' => 'POS cash sale '.$data['transaction_number'],
                    'direction' => 'in', 'amount' => $outstanding, 'is_reconciled' => false,
                    'created_by' => $request->user()->id,
                ]);
            }

            DB::table('pos_transactions')->insert([
                'company_id' => $companyId, 'branch_id' => $till->branch_id,
                'pos_session_id' => $till->id, 'customer_invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id, 'customer_receipt_id' => $receipt->id,
                'transaction_number' => $data['transaction_number'], 'amount' => $outstanding,
                'cash_tendered' => $paymentMethod === 'cash' ? $tendered : 0,
                'change_amount' => $change, 'payment_method' => $paymentMethod,
                'reference' => $data['reference'] ?? ($data['eftpos_authorization_code'] ?? null),
                'eftpos_provider' => $paymentMethod === 'eftpos' ? $data['eftpos_provider'] : null,
                'eftpos_terminal_id' => $paymentMethod === 'eftpos' ? ($data['eftpos_terminal_id'] ?? null) : null,
                'eftpos_authorization_code' => $paymentMethod === 'eftpos' ? $data['eftpos_authorization_code'] : null,
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $cashSales = (float) DB::table('pos_transactions')->where('pos_session_id', $till->id)
                ->where('payment_method', 'cash')->sum('amount');
            $cashRefunds = (float) DB::table('pos_refunds')->where('pos_session_id', $till->id)->where('status', 'posted')->sum('amount');
            $cashVoids = (float) DB::table('pos_voids')->where('pos_session_id', $till->id)->where('status', 'posted')->sum('amount');
            DB::table('pos_sessions')->where('id', $till->id)->update([
                'expected_cash' => round((float) $till->opening_float + $cashSales - $cashRefunds - $cashVoids, 2),
                'updated_at' => now(),
            ]);
        });

        return back()->with('status', $data['payment_method'] === 'cash'
            ? 'POS cash sale recorded, customer invoice settled and bank receipt posted. Change is calculated automatically.'
            : 'EFTPOS payment recorded against the customer invoice. The amount is held in EFTPOS clearing until its provider settlement batch is reconciled.');
    }

    private function eftposClearingBankAccount(int $companyId, int $branchId): BankAccount
    {
        $clearing = Account::firstOrCreate(
            ['company_id' => $companyId, 'account_code' => '1160'],
            ['name' => 'EFTPOS Clearing', 'account_type' => 'asset', 'normal_balance' => 'debit',
                'is_control_account' => true, 'is_active' => true]
        );
        abort_unless($clearing->account_type === 'asset' && $clearing->normal_balance === 'debit' && $clearing->is_active,
            422, 'EFTPOS clearing account 1160 must be an active debit-normal asset.');

        $code = 'EFTPOS-CLEAR-'.$branchId;
        $account = BankAccount::firstOrCreate(
            ['company_id' => $companyId, 'code' => $code],
            ['branch_id' => $branchId, 'account_id' => $clearing->id,
                'name' => 'EFTPOS Clearing · Branch '.$branchId, 'currency' => 'PGK', 'is_active' => true]
        );
        abort_unless((int) $account->branch_id === $branchId && (int) $account->account_id === (int) $clearing->id
            && $account->currency === 'PGK' && $account->is_active, 409,
            'The branch EFTPOS clearing bank-account mapping is inconsistent. Ask Finance to review it.');

        return $account;
    }

    public function close(Request $request, int $session)
    {
        CompanyAuthorizer::requirePermission($request, 'sales.approve');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate(['counted_cash' => ['required', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:1000']]);

        DB::transaction(function () use ($session, $companyId, $branchId, $data, $request) {
            $till = DB::table('pos_sessions')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->find($session);
            abort_unless($till && $till->status === 'open', 409, 'Only open till sessions can be closed.');
            $cashSales = (float) DB::table('pos_transactions')->where('pos_session_id', $till->id)
                ->where('payment_method', 'cash')->sum('amount');
            $cashRefunds = (float) DB::table('pos_refunds')->where('pos_session_id', $till->id)->where('status', 'posted')->sum('amount');
            $cashVoids = (float) DB::table('pos_voids')->where('pos_session_id', $till->id)->where('status', 'posted')->sum('amount');
            $expected = round((float) $till->opening_float + $cashSales - $cashRefunds - $cashVoids, 2);
            $counted = round((float) $data['counted_cash'], 2);
            $variance = round($counted - $expected, 2);
            $varianceJournalId = null;
            if (abs($variance) > 0.009) {
                $bank = BankAccount::where('company_id', $companyId)->where('is_active', true)
                    ->where('branch_id', $till->branch_id)->lockForUpdate()->findOrFail($till->cash_bank_account_id);
                $bankLedger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
                abort_unless($bankLedger->account_type === 'asset' && $bankLedger->normal_balance === 'debit', 422, 'Till ledger must be a debit-normal asset.');
                $surplus = $variance > 0;
                $varianceAccount = Account::firstOrCreate(
                    ['company_id' => $companyId, 'account_code' => $surplus ? '4290' : '6590'],
                    ['name' => $surplus ? 'Cash over and short income' : 'Cash over and short expense',
                     'account_type' => $surplus ? 'income' : 'expense',
                     'normal_balance' => $surplus ? 'credit' : 'debit',
                     'is_control_account' => false, 'is_active' => true]
                );
                $expectedType = $surplus ? 'income' : 'expense';
                $expectedNormal = $surplus ? 'credit' : 'debit';
                abort_unless($varianceAccount->account_type === $expectedType && $varianceAccount->normal_balance === $expectedNormal, 422, 'Cash over/short account has an incompatible account type.');
                $amount = abs($variance);
                $journal = JournalEntry::create([
                    'company_id' => $companyId, 'branch_id' => $till->branch_id,
                    'journal_number' => 'POS-CLOSE-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                    'journal_date' => now()->toDateString(), 'source' => 'pos_cash_variance', 'status' => 'posted',
                    'description' => 'POS till cash variance · '.$till->session_number,
                    'created_by' => $request->user()->id, 'posted_by' => $request->user()->id, 'posted_at' => now(),
                ]);
                if ($surplus) {
                    JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $bankLedger->id, 'description' => 'Till cash surplus', 'debit' => $amount, 'credit' => 0]);
                    JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $varianceAccount->id, 'description' => 'Till cash surplus', 'debit' => 0, 'credit' => $amount]);
                } else {
                    JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $varianceAccount->id, 'description' => 'Till cash shortage', 'debit' => $amount, 'credit' => 0]);
                    JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $bankLedger->id, 'description' => 'Till cash shortage', 'debit' => 0, 'credit' => $amount]);
                }
                BankTransaction::create([
                    'company_id' => $companyId, 'branch_id' => $till->branch_id, 'bank_account_id' => $bank->id,
                    'journal_entry_id' => $journal->id, 'transaction_date' => now()->toDateString(),
                    'reference' => $till->session_number, 'description' => 'POS till cash variance',
                    'direction' => $surplus ? 'in' : 'out', 'amount' => $amount,
                    'is_reconciled' => false, 'created_by' => $request->user()->id,
                ]);
                $varianceJournalId = $journal->id;
            }
            DB::table('pos_sessions')->where('id', $till->id)->update([
                'status' => 'closed', 'expected_cash' => $expected, 'counted_cash' => $counted,
                'cash_variance' => $variance, 'variance_journal_entry_id' => $varianceJournalId,
                'closed_by' => $request->user()->id, 'closed_at' => now(),
                'notes' => $data['notes'] ?? $till->notes, 'updated_at' => now(),
            ]);
        });

        return back()->with('status', 'POS till closed. Expected cash and counted cash variance have been recorded for review.');
    }
}
