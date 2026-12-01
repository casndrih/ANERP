<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosEftposSettlementController extends Controller
{
    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'destination_bank_account_id' => ['required', 'integer', Rule::exists('bank_accounts', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('is_active', true))],
            'settlement_reference' => ['required', 'string', 'max:120'],
            'settlement_date' => ['required', 'date'],
            'fee_amount' => ['required', 'numeric', 'min:0'],
            'eftpos_transaction_ids' => ['required', 'array', 'min:1', 'max:200'],
            'eftpos_transaction_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $transactions = DB::table('pos_transactions')->where('company_id', $companyId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->whereIn('id', $data['eftpos_transaction_ids'])
                ->where('payment_method', 'eftpos')->where('status', 'posted')
                ->where(function ($query) {
                    $query->whereNull('eftpos_provider_status')
                        ->orWhereNotIn('eftpos_provider_status', ['declined', 'reversed', 'reversed_after_settlement']);
                })
                ->orderBy('id')->lockForUpdate()->get();

            if ($transactions->count() !== count($data['eftpos_transaction_ids'])) {
                throw ValidationException::withMessages(['eftpos_transaction_ids' => 'Select only posted EFTPOS transactions belonging to your company and branch.']);
            }

            if ($transactions->pluck('branch_id')->unique()->count() !== 1) {
                throw ValidationException::withMessages(['eftpos_transaction_ids' => 'A provider settlement batch cannot combine transactions from different branches.']);
            }

            $providers = $transactions->pluck('eftpos_provider')->filter()->unique()->values();
            if ($providers->count() !== 1) {
                throw ValidationException::withMessages(['eftpos_transaction_ids' => 'A settlement batch must contain transactions from one EFTPOS provider only.']);
            }

            $alreadyReserved = DB::table('pos_eftpos_settlement_lines as lines')
                ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'lines.pos_eftpos_settlement_id')
                ->whereIn('lines.pos_transaction_id', $transactions->pluck('id'))
                ->whereIn('settlements.status', ['draft', 'posted'])->exists();
            if ($alreadyReserved) {
                throw ValidationException::withMessages(['eftpos_transaction_ids' => 'One or more transactions are already reserved by an active settlement batch.']);
            }

            $transactionBranchId = (int) $transactions->first()->branch_id;
            $bank = BankAccount::where('company_id', $companyId)->where('branch_id', $transactionBranchId)
                ->where('is_active', true)->lockForUpdate()->findOrFail($data['destination_bank_account_id']);
            abort_unless($bank->branch_id && $bank->currency === 'PGK', 422, 'Choose a PGK bank account assigned to the active branch.');
            $bankLedger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
            abort_unless($bankLedger->account_type === 'asset' && $bankLedger->normal_balance === 'debit' && $bankLedger->is_active,
                422, 'The settlement destination must map to an active debit-normal asset account.');
            abort_if($bankLedger->account_code === '1160', 422, 'Choose the actual bank deposit account, not EFTPOS clearing.');

            if (DB::table('pos_eftpos_settlements')->where('company_id', $companyId)
                ->where('provider_name', $providers->first())
                ->where('settlement_reference', $data['settlement_reference'])->exists()) {
                throw ValidationException::withMessages(['settlement_reference' => 'This provider settlement reference has already been recorded.']);
            }

            $gross = round((float) $transactions->sum('amount'), 2);
            $fee = round((float) $data['fee_amount'], 2);
            if ($fee >= $gross) {
                throw ValidationException::withMessages(['fee_amount' => 'Merchant fees must be lower than the gross settlement amount.']);
            }

            $settlementId = DB::table('pos_eftpos_settlements')->insertGetId([
                'company_id' => $companyId, 'branch_id' => $transactions->first()->branch_id,
                'destination_bank_account_id' => $bank->id, 'provider_name' => $providers->first(),
                'settlement_reference' => $data['settlement_reference'], 'settlement_date' => $data['settlement_date'],
                'gross_amount' => $gross, 'fee_amount' => $fee, 'net_amount' => round($gross - $fee, 2),
                'status' => 'draft', 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach ($transactions as $transaction) {
                DB::table('pos_eftpos_settlement_lines')->insert([
                    'pos_eftpos_settlement_id' => $settlementId, 'pos_transaction_id' => $transaction->id,
                    'amount' => $transaction->amount, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return back()->with('status', 'EFTPOS settlement batch saved as a draft. Transactions are reserved against duplicate settlement until it is posted or cancelled.');
    }

    public function post(Request $request, int $settlement)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        DB::transaction(function () use ($settlement, $companyId, $branchId, $request) {
            $document = DB::table('pos_eftpos_settlements')->where('company_id', $companyId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->lockForUpdate()->find($settlement);
            abort_unless($document && $document->status === 'draft', 409, 'Only draft EFTPOS settlements can be posted.');
            abort_if((int) $document->created_by === (int) $request->user()->id, 403, 'The settlement creator cannot post their own batch.');

            $lines = DB::table('pos_eftpos_settlement_lines as lines')
                ->join('pos_transactions as transactions', 'transactions.id', '=', 'lines.pos_transaction_id')
                ->where('lines.pos_eftpos_settlement_id', $document->id)
                ->orderBy('transactions.id')->lockForUpdate()
                ->select('lines.*', 'transactions.payment_method', 'transactions.status as transaction_status',
                    'transactions.eftpos_provider', 'transactions.eftpos_provider_status', 'transactions.amount as transaction_amount')
                ->get();
            abort_if($lines->isEmpty(), 409, 'An EFTPOS settlement must contain at least one transaction.');
            foreach ($lines as $line) {
                abort_unless($line->payment_method === 'eftpos' && $line->transaction_status === 'posted'
                    && $line->eftpos_provider === $document->provider_name
                    && !in_array($line->eftpos_provider_status, ['declined', 'reversed', 'reversed_after_settlement'], true)
                    && abs((float) $line->amount - (float) $line->transaction_amount) < 0.009,
                    409, 'A selected EFTPOS transaction changed or no longer matches this settlement.');
            }
            $otherActive = DB::table('pos_eftpos_settlement_lines as lines')
                ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'lines.pos_eftpos_settlement_id')
                ->whereIn('lines.pos_transaction_id', $lines->pluck('pos_transaction_id'))
                ->where('settlements.id', '!=', $document->id)
                ->whereIn('settlements.status', ['draft', 'posted'])->exists();
            abort_if($otherActive, 409, 'A transaction is already claimed by another active settlement batch.');

            $gross = round((float) $lines->sum('amount'), 2);
            abort_unless(abs($gross - (float) $document->gross_amount) < 0.009
                && abs(round($gross - (float) $document->fee_amount, 2) - (float) $document->net_amount) < 0.009,
                409, 'Settlement totals no longer agree with the selected EFTPOS transactions.');

            $bank = BankAccount::where('company_id', $companyId)->where('branch_id', $document->branch_id)
                ->where('is_active', true)->lockForUpdate()->findOrFail($document->destination_bank_account_id);
            abort_unless($bank->currency === 'PGK', 422, 'EFTPOS settlement bank account must use PGK.');
            $bankLedger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
            abort_unless($bankLedger->account_type === 'asset' && $bankLedger->normal_balance === 'debit'
                && $bankLedger->is_active && $bankLedger->account_code !== '1160',
                422, 'The destination must be an active bank asset account, not the EFTPOS clearing account.');

            $clearing = Account::where('company_id', $companyId)->where('account_code', '1160')->lockForUpdate()->firstOrFail();
            abort_unless($clearing->account_type === 'asset' && $clearing->normal_balance === 'debit' && $clearing->is_active,
                422, 'EFTPOS clearing control account 1160 is not configured correctly.');
            $fees = Account::firstOrCreate(
                ['company_id' => $companyId, 'account_code' => '6450'],
                ['name' => 'EFTPOS Merchant Fees', 'account_type' => 'expense', 'normal_balance' => 'debit',
                    'is_control_account' => false, 'is_active' => true]
            );
            abort_unless($fees->account_type === 'expense' && $fees->normal_balance === 'debit' && $fees->is_active,
                422, 'Merchant fee account 6450 must be an active debit-normal expense.');

            $journal = JournalEntry::create([
                'company_id' => $companyId, 'branch_id' => $document->branch_id,
                'journal_number' => 'EFTPOS-SETTLE-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date' => $document->settlement_date, 'source' => 'pos_eftpos_settlement', 'status' => 'posted',
                'description' => 'EFTPOS settlement '.$document->provider_name.' · '.$document->settlement_reference,
                'created_by' => $document->created_by, 'posted_by' => $request->user()->id, 'posted_at' => now(),
            ]);
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $bankLedger->id,
                'description' => 'EFTPOS net settlement received', 'debit' => $document->net_amount, 'credit' => 0]);
            if ((float) $document->fee_amount > 0) {
                JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $fees->id,
                    'description' => 'EFTPOS merchant service fee', 'debit' => $document->fee_amount, 'credit' => 0]);
            }
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $clearing->id,
                'description' => 'Clear EFTPOS takings '.$document->settlement_reference, 'debit' => 0, 'credit' => $document->gross_amount]);

            $bankTransaction = BankTransaction::create([
                'company_id' => $companyId, 'branch_id' => $document->branch_id,
                'bank_account_id' => $bank->id, 'journal_entry_id' => $journal->id,
                'transaction_date' => $document->settlement_date,
                'reference' => $document->settlement_reference,
                'description' => 'EFTPOS net settlement · '.$document->provider_name,
                'direction' => 'in', 'amount' => $document->net_amount,
                'is_reconciled' => false, 'created_by' => $request->user()->id,
            ]);

            DB::table('pos_eftpos_settlements')->where('id', $document->id)->update([
                'status' => 'posted', 'journal_entry_id' => $journal->id,
                'bank_transaction_id' => $bankTransaction->id,
                'posted_by' => $request->user()->id, 'posted_at' => now(), 'updated_at' => now(),
            ]);
        });

        return back()->with('status', 'EFTPOS settlement posted. Net funds and merchant fees are journalled, and the bank deposit is ready for bank reconciliation.');
    }

    public function cancel(Request $request, int $settlement)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        DB::transaction(function () use ($settlement, $companyId, $branchId, $request) {
            $document = DB::table('pos_eftpos_settlements')->where('company_id', $companyId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->lockForUpdate()->find($settlement);
            abort_unless($document && $document->status === 'draft', 409, 'Only draft EFTPOS settlements can be cancelled.');
            abort_unless((int) $document->created_by === (int) $request->user()->id, 403, 'Only the settlement creator can cancel this batch.');
            DB::table('pos_eftpos_settlements')->where('id', $document->id)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
        });

        return back()->with('status', 'EFTPOS settlement draft cancelled. Its transactions are available for a corrected batch.');
    }
}
