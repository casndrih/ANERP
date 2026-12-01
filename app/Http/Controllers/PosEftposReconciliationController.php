<?php

namespace App\Http\Controllers;

use App\Support\CompanyAuthorizer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PosEftposReconciliationController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');

        return view('finance.eftpos-reconciliation.index', $this->reportData($request));
    }

    public function export(Request $request): StreamedResponse
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $data = $this->reportData($request);

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Record type', 'Reference', 'Provider', 'Date', 'POS transaction',
                'Status', 'Amount PGK', 'Fee PGK', 'Net/bank amount PGK', 'Bank account',
                'Bank reference', 'Bank reconciled', 'Reason / evidence']);

            foreach ($data['unsettledTransactions'] as $row) {
                fputcsv($out, ['unsettled_transaction', $row->transaction_number, $row->eftpos_provider,
                    $row->transaction_date, $row->transaction_number, $row->eftpos_provider_status ?: 'awaiting_settlement',
                    $row->amount, 0, $row->amount, '', '', '', '']);
            }
            foreach ($data['blockedTransactions'] as $row) {
                fputcsv($out, ['provider_block', $row->transaction_number, $row->eftpos_provider,
                    $row->transaction_date, $row->transaction_number, $row->eftpos_provider_status,
                    $row->amount, 0, 0, '', '', '', 'Not eligible for settlement']);
            }
            foreach ($data['settlements'] as $row) {
                fputcsv($out, ['settlement', $row->settlement_reference, $row->provider_name,
                    $row->settlement_date, '', $row->status, $row->gross_amount, $row->fee_amount,
                    $row->net_amount, $row->bank_account_name, $row->bank_reference,
                    $row->bank_reconciled === null ? '' : ($row->bank_reconciled ? 'yes' : 'no'),
                    'POS line gross: '.$row->line_gross_amount.'; variance: '.$row->gross_variance]);
            }
            foreach ($data['reversalCases'] as $row) {
                fputcsv($out, ['reversal_case', $row->case_reference, $row->provider_name,
                    $row->chargeback_date, $row->transaction_number, $row->status,
                    $row->amount, $row->provider_fee, $row->bank_amount, $row->bank_account_name,
                    $row->bank_reference, $row->bank_reconciled === null ? '' : ($row->bank_reconciled ? 'yes' : 'no'),
                    trim($row->reason.' '.$row->evidence_reference)]);
            }
            foreach ($data['providerExceptions'] as $row) {
                fputcsv($out, ['provider_event_exception', $row->event_id, $row->provider,
                    $row->received_at, $row->transaction_number, $row->processing_status,
                    $row->amount, 0, 0, '', '', '', $row->processing_message ?: $row->event_type]);
            }
            fclose($out);
        }, 'anerp-eftpos-reconciliation-'.$data['to']->format('Ymd').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function reportData(Request $request): array
    {
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $to = Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay();
        $from = Carbon::parse($filters['from'] ?? $to->copy()->startOfMonth()->toDateString())->startOfDay();
        abort_if($from->gt($to), 422, 'Start date must not be after end date.');

        $unsettledBase = DB::table('pos_transactions as transactions')
            ->where('transactions.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('transactions.branch_id', $branchId))
            ->where('transactions.payment_method', 'eftpos')
            ->where('transactions.status', 'posted')
            ->whereBetween('transactions.created_at', [$from, $to])
            ->where(function ($q) {
                $q->whereNull('transactions.eftpos_provider_status')
                    ->orWhereNotIn('transactions.eftpos_provider_status', ['declined', 'reversed', 'reversed_after_settlement']);
            })
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('pos_eftpos_settlement_lines as lines')
                    ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'lines.pos_eftpos_settlement_id')
                    ->whereColumn('lines.pos_transaction_id', 'transactions.id')
                    ->whereIn('settlements.status', ['draft', 'posted']);
            });

        $unsettledTransactions = (clone $unsettledBase)
            ->select('transactions.id', 'transactions.transaction_number',
                'transactions.eftpos_provider', 'transactions.eftpos_provider_status',
                'transactions.amount', 'transactions.created_at as transaction_date')
            ->orderBy('transactions.created_at')->limit(500)->get();

        $blockedTransactions = DB::table('pos_transactions as transactions')
            ->where('transactions.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('transactions.branch_id', $branchId))
            ->where('transactions.payment_method', 'eftpos')->where('transactions.status', 'posted')
            ->whereIn('transactions.eftpos_provider_status', ['declined', 'reversed', 'reversed_after_settlement'])
            ->whereBetween('transactions.created_at', [$from, $to])
            ->select('transactions.id', 'transactions.transaction_number', 'transactions.eftpos_provider',
                'transactions.eftpos_provider_status', 'transactions.amount',
                'transactions.created_at as transaction_date')
            ->orderByDesc('transactions.created_at')->limit(500)->get();

        $settlements = DB::table('pos_eftpos_settlements as settlements')
            ->join('bank_accounts', 'bank_accounts.id', '=', 'settlements.destination_bank_account_id')
            ->leftJoin('bank_transactions', 'bank_transactions.id', '=', 'settlements.bank_transaction_id')
            ->where('settlements.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('settlements.branch_id', $branchId))
            ->whereBetween('settlements.settlement_date', [$from->toDateString(), $to->toDateString()])
            ->select('settlements.*', 'bank_accounts.name as bank_account_name',
                'bank_transactions.reference as bank_reference',
                'bank_transactions.amount as bank_transaction_amount',
                'bank_transactions.is_reconciled as bank_reconciled')
            ->selectSub(function ($q) {
                $q->from('pos_eftpos_settlement_lines')
                    ->whereColumn('pos_eftpos_settlement_lines.pos_eftpos_settlement_id', 'settlements.id')
                    ->selectRaw('COUNT(*)');
            }, 'transaction_count')
            ->selectSub(function ($q) {
                $q->from('pos_eftpos_settlement_lines')
                    ->whereColumn('pos_eftpos_settlement_lines.pos_eftpos_settlement_id', 'settlements.id')
                    ->selectRaw('COALESCE(SUM(amount), 0)');
            }, 'line_gross_amount')
            ->orderByDesc('settlements.settlement_date')->orderByDesc('settlements.id')->limit(500)->get()
            ->map(function ($row) {
                $row->gross_variance = round((float) $row->gross_amount - (float) $row->line_gross_amount, 2);
                $row->bank_variance = $row->status === 'posted' && $row->bank_transaction_amount !== null
                    ? round((float) $row->net_amount - (float) $row->bank_transaction_amount, 2) : null;
                return $row;
            });

        $reversalCases = DB::table('pos_eftpos_reversal_cases as cases')
            ->join('pos_transactions as transactions', 'transactions.id', '=', 'cases.pos_transaction_id')
            ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'cases.pos_eftpos_settlement_id')
            ->leftJoin('bank_transactions', 'bank_transactions.id', '=', 'cases.bank_transaction_id')
            ->leftJoin('bank_accounts', 'bank_accounts.id', '=', 'bank_transactions.bank_account_id')
            ->where('cases.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('cases.branch_id', $branchId))
            ->whereBetween('cases.chargeback_date', [$from->toDateString(), $to->toDateString()])
            ->select('cases.*', 'transactions.transaction_number',
                'settlements.settlement_reference as original_settlement_reference',
                'bank_transactions.amount as bank_amount', 'bank_transactions.reference as bank_reference',
                'bank_transactions.is_reconciled as bank_reconciled', 'bank_accounts.name as bank_account_name')
            ->orderByDesc('cases.chargeback_date')->orderByDesc('cases.id')->limit(500)->get();

        $providerExceptions = DB::table('pos_eftpos_provider_events as events')
            ->join('pos_transactions as transactions', 'transactions.id', '=', 'events.pos_transaction_id')
            ->where('transactions.company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('transactions.branch_id', $branchId))
            ->where('events.processing_status', 'needs_reconciliation')
            ->whereBetween('events.received_at', [$from, $to])
            ->select('events.*', 'transactions.transaction_number')
            ->orderByDesc('events.received_at')->limit(500)->get();

        $linkedBankIds = DB::table('pos_eftpos_settlements')
            ->where('company_id', $companyId)->where('status', 'posted')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('settlement_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('bank_transaction_id')->pluck('bank_transaction_id')
            ->merge(DB::table('pos_eftpos_reversal_cases')
                ->where('company_id', $companyId)->where('status', 'posted')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('chargeback_date', [$from->toDateString(), $to->toDateString()])
                ->whereNotNull('bank_transaction_id')->pluck('bank_transaction_id'))->unique()->values();

        $pendingBank = DB::table('bank_transactions')->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('id', $linkedBankIds)->where('is_reconciled', false)->get(['id', 'amount']);

        $totals = [
            'unsettled_count' => $unsettledBase->count(),
            'unsettled_amount' => round((float) (clone $unsettledBase)->sum('transactions.amount'), 2),
            'blocked_count' => $blockedTransactions->count(),
            'blocked_amount' => round((float) $blockedTransactions->sum('amount'), 2),
            'draft_settlement_count' => $settlements->where('status', 'draft')->count(),
            'draft_settlement_gross' => round((float) $settlements->where('status', 'draft')->sum('gross_amount'), 2),
            'posted_settlement_count' => $settlements->where('status', 'posted')->count(),
            'posted_settlement_net' => round((float) $settlements->where('status', 'posted')->sum('net_amount'), 2),
            'open_reversal_count' => $reversalCases->where('status', 'draft')->count(),
            'open_reversal_amount' => round((float) $reversalCases->where('status', 'draft')->sum('amount'), 2),
            'posted_reversal_amount' => round((float) $reversalCases->where('status', 'posted')->sum('amount'), 2),
            'provider_attention_count' => $providerExceptions->count(),
            'pending_bank_count' => $pendingBank->count(),
            'pending_bank_amount' => round((float) $pendingBank->sum('amount'), 2),
        ];

        return compact('companyId', 'branchId', 'from', 'to', 'unsettledTransactions',
            'blockedTransactions', 'settlements', 'reversalCases', 'providerExceptions', 'totals');
    }
}
