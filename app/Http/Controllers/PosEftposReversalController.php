<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankTransaction;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosEftposReversalController extends Controller
{
    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'provider_event_id' => ['required', 'integer', 'min:1'],
            'case_reference' => ['required', 'string', 'max:120'],
            'reason_code' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:500'],
            'evidence_reference' => ['nullable', 'string', 'max:500'],
            'chargeback_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'provider_fee' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($data, $companyId, $branchId, $request) {
            $event = DB::table('pos_eftpos_provider_events')->where('id', $data['provider_event_id'])
                ->where('event_type', 'reversal.confirmed')->where('signature_verified', true)
                ->lockForUpdate()->first();
            abort_unless($event, 404, 'A verified provider-confirmed reversal event is required.');

            $transaction = DB::table('pos_transactions')->where('id', $event->pos_transaction_id)
                ->where('company_id', $companyId)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->first();
            abort_unless($transaction, 404, 'The EFTPOS transaction is outside your active company or branch.');
            abort_unless($transaction->payment_method === 'eftpos'
                && $transaction->eftpos_provider_status === 'reversed_after_settlement', 409,
                'Only provider-confirmed reversals received after a posted settlement can be raised here.');

            $settlement = DB::table('pos_eftpos_settlement_lines as lines')
                ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'lines.pos_eftpos_settlement_id')
                ->where('lines.pos_transaction_id', $transaction->id)->where('settlements.status', 'posted')
                ->where('settlements.company_id', $companyId)->lockForUpdate()
                ->select('settlements.*')->first();
            abort_unless($settlement, 409, 'The transaction has no posted EFTPOS settlement.');

            abort_if(DB::table('pos_eftpos_reversal_cases')->where('provider_event_id', $event->id)->exists(), 409,
                'A reversal case already exists for this provider event.');
            $reserved = (float) DB::table('pos_eftpos_reversal_cases')->where('pos_transaction_id', $transaction->id)
                ->whereIn('status', ['draft', 'posted'])->sum('amount');
            $amount = round((float) $data['amount'], 2);
            $fee = round((float) $data['provider_fee'], 2);
            abort_if($amount <= 0 || $amount + $reserved - (float) $transaction->amount > 0.009, 422,
                'The reversal amount exceeds the remaining settled transaction value.');
            abort_if($fee > $amount, 422, 'The provider fee cannot exceed the reversal amount.');

            DB::table('pos_eftpos_reversal_cases')->insert([
                'company_id' => $companyId, 'branch_id' => $transaction->branch_id,
                'pos_transaction_id' => $transaction->id, 'pos_eftpos_settlement_id' => $settlement->id,
                'provider_event_id' => $event->id, 'provider_name' => $event->provider,
                'provider_reference' => $event->provider_reference,
                'case_reference' => $data['case_reference'], 'reason_code' => $data['reason_code'] ?? null,
                'reason' => $data['reason'], 'evidence_reference' => $data['evidence_reference'] ?? null,
                'chargeback_date' => $data['chargeback_date'], 'amount' => $amount,
                'provider_fee' => $fee, 'currency' => 'PGK', 'status' => 'draft',
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return back()->with('status', 'EFTPOS reversal case saved as a draft. A different finance user must approve and post it.');
    }

    public function post(Request $request, int $case)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.post');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);

        DB::transaction(function () use ($case, $companyId, $branchId, $request) {
            $document = DB::table('pos_eftpos_reversal_cases')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->find($case);
            abort_unless($document && $document->status === 'draft', 409, 'Only draft reversal cases can be approved and posted.');
            abort_if((int) $document->created_by === (int) $request->user()->id, 403,
                'The reversal case creator cannot approve or post their own case.');

            $transaction = DB::table('pos_transactions')->where('id', $document->pos_transaction_id)
                ->where('company_id', $companyId)->lockForUpdate()->first();
            abort_unless($transaction && $transaction->eftpos_provider_status === 'reversed_after_settlement', 409,
                'The transaction is no longer in the expected post-settlement reversal state.');
            $settlement = DB::table('pos_eftpos_settlements')->where('id', $document->pos_eftpos_settlement_id)
                ->where('company_id', $companyId)->where('status', 'posted')->lockForUpdate()->first();
            abort_unless($settlement, 409, 'The original settlement is not posted.');

            $bank = DB::table('bank_accounts')->where('id', $settlement->destination_bank_account_id)
                ->where('company_id', $companyId)->where('branch_id', $document->branch_id)
                ->where('is_active', true)->lockForUpdate()->first();
            abort_unless($bank && $bank->currency === 'PGK', 422, 'The original settlement bank account is unavailable or not PGK.');
            $bankLedger = Account::where('company_id', $companyId)->whereKey($bank->account_id)->firstOrFail();
            abort_unless($bankLedger->account_type === 'asset' && $bankLedger->normal_balance === 'debit'
                && $bankLedger->is_active && $bankLedger->account_code !== '1160', 422,
                'The settlement destination must be an active bank asset account.');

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

            $amount = (float) $document->amount;
            $fee = (float) $document->provider_fee;
            $bankOut = round($amount + $fee, 2);
            $journal = JournalEntry::create([
                'company_id' => $companyId, 'branch_id' => $document->branch_id,
                'journal_number' => 'EFTPOS-REV-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'journal_date' => $document->chargeback_date, 'source' => 'pos_eftpos_reversal',
                'status' => 'posted', 'description' => 'EFTPOS reversal '.$document->provider_name.' · '.$document->case_reference,
                'created_by' => $document->created_by, 'posted_by' => $request->user()->id, 'posted_at' => now(),
            ]);
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $clearing->id,
                'description' => 'Reverse settled EFTPOS takings '.$document->case_reference, 'debit' => $amount, 'credit' => 0]);
            if ($fee > 0) {
                JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $fees->id,
                    'description' => 'EFTPOS chargeback fee '.$document->case_reference, 'debit' => $fee, 'credit' => 0]);
            }
            JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $bankLedger->id,
                'description' => 'EFTPOS chargeback bank debit '.$document->case_reference, 'debit' => 0, 'credit' => $bankOut]);

            $bankTransaction = BankTransaction::create([
                'company_id' => $companyId, 'branch_id' => $document->branch_id,
                'bank_account_id' => $bank->id, 'journal_entry_id' => $journal->id,
                'transaction_date' => $document->chargeback_date, 'reference' => $document->case_reference,
                'description' => 'EFTPOS chargeback · '.$document->provider_name.' · '.$document->reason,
                'direction' => 'out', 'amount' => $bankOut, 'is_reconciled' => false,
                'created_by' => $request->user()->id,
            ]);

            DB::table('pos_eftpos_reversal_cases')->where('id', $document->id)->update([
                'status' => 'posted', 'journal_entry_id' => $journal->id,
                'bank_transaction_id' => $bankTransaction->id, 'posted_by' => $request->user()->id,
                'posted_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return back()->with('status', 'EFTPOS reversal approved and posted. The original receipt and settlement remain unchanged; the bank debit is ready for reconciliation.');
    }

    public function cancel(Request $request, int $case)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        DB::transaction(function () use ($case, $companyId, $branchId, $request) {
            $document = DB::table('pos_eftpos_reversal_cases')->where('company_id', $companyId)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->lockForUpdate()->find($case);
            abort_unless($document && $document->status === 'draft'
                && (int) $document->created_by === (int) $request->user()->id, 409,
                'Only the creator can cancel their own draft reversal case.');
            DB::table('pos_eftpos_reversal_cases')->where('id', $document->id)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
        });
        return back()->with('status', 'EFTPOS reversal case cancelled.');
    }
}
