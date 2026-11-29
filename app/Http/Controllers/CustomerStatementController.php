<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerCreditNote;
use App\Models\CustomerInvoice;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerStatementController extends Controller
{
    public function download(Request $request, int $customer)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $period = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $account = Customer::query()->where('company_id', $companyId)
            ->where('is_active', true)->findOrFail($customer);

        $invoices = CustomerInvoice::query()->where('company_id', $companyId)
            ->where('customer_id', $account->id)->where('status', 'posted')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['id', 'invoice_number', 'invoice_date', 'description', 'amount', 'currency']);

        $receipts = DB::table('customer_receipt_allocations')
            ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'customer_receipt_allocations.customer_invoice_id')
            ->where('customer_receipts.company_id', $companyId)
            ->where('customer_receipts.customer_id', $account->id)
            ->where('customer_invoices.customer_id', $account->id)
            ->where('customer_invoices.company_id', $companyId)
            ->where('customer_invoices.status', 'posted')
            ->where('customer_receipts.status', 'posted')
            ->when($branchId, fn ($q) => $q
                ->where('customer_receipts.branch_id', $branchId)
                ->where('customer_invoices.branch_id', $branchId))
            ->get([
                'customer_receipts.id', 'customer_receipts.receipt_number',
                'customer_receipts.receipt_date', 'customer_receipts.description',
                'customer_receipt_allocations.amount', 'customer_receipts.currency',
            ]);

        $credits = CustomerCreditNote::query()->where('company_id', $companyId)
            ->where('customer_id', $account->id)->where('status', 'posted')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['credit_note_number', 'credit_note_date', 'description', 'amount', 'currency']);

        $entries = collect();
        foreach ($invoices as $invoice) {
            $entries->push([
                'date' => $invoice->invoice_date->toDateString(), 'reference' => $invoice->invoice_number,
                'type' => 'Invoice', 'description' => $invoice->description,
                'debit' => (float) $invoice->amount, 'credit' => 0.0, 'currency' => $invoice->currency,
            ]);
        }
        foreach ($receipts as $receipt) {
            $entries->push([
                'date' => $receipt->receipt_date, 'reference' => $receipt->receipt_number,
                'type' => 'Receipt allocation', 'description' => $receipt->description,
                'debit' => 0.0, 'credit' => (float) $receipt->amount, 'currency' => $receipt->currency,
            ]);
        }
        foreach ($credits as $credit) {
            $entries->push([
                'date' => $credit->credit_note_date->toDateString(), 'reference' => $credit->credit_note_number,
                'type' => 'Credit note', 'description' => $credit->description,
                'debit' => 0.0, 'credit' => (float) $credit->amount, 'currency' => $credit->currency,
            ]);
        }

        $entries = $entries->sortBy(['date', 'reference'])->values();
        $opening = $period['from'] ?? null
            ? round((float) $entries->filter(fn ($entry) => $entry['date'] < $period['from'])->sum(fn ($entry) => $entry['debit'] - $entry['credit']), 2)
            : 0.0;
        $entries = $entries
            ->when($period['from'] ?? null, fn ($rows, $date) => $rows->filter(fn ($entry) => $entry['date'] >= $date))
            ->when($period['to'] ?? null, fn ($rows, $date) => $rows->filter(fn ($entry) => $entry['date'] <= $date))
            ->values();
        $balance = $opening;
        $entries = $entries->map(function (array $entry) use (&$balance): array {
            $balance = round($balance + $entry['debit'] - $entry['credit'], 2);
            $entry['balance'] = $balance;
            return $entry;
        });

        $filename = 'customer-statement-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $account->code) . '.csv';
        return response()->streamDownload(function () use ($account, $entries, $period, $opening, $balance) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ANERP Customer Statement']);
            fputcsv($out, ['Customer', $account->code . ' - ' . $account->name]);
            fputcsv($out, ['TIN', $account->tin ?? '']);
            fputcsv($out, ['Period from', $period['from'] ?? 'All history']);
            fputcsv($out, ['Period to', $period['to'] ?? 'Current']);
            fputcsv($out, []);
            fputcsv($out, ['Date', 'Reference', 'Transaction', 'Description', 'Debit (PGK)', 'Credit (PGK)', 'Balance (PGK)']);
            fputcsv($out, ['', '', 'Opening balance', '', '', '', number_format($opening, 2, '.', '')]);
            foreach ($entries as $entry) {
                fputcsv($out, [
                    $entry['date'], $entry['reference'], $entry['type'], $entry['description'],
                    number_format($entry['debit'], 2, '.', ''),
                    number_format($entry['credit'], 2, '.', ''),
                    number_format($entry['balance'], 2, '.', ''),
                ]);
            }
            fputcsv($out, []);
            fputcsv($out, ['Closing balance', '', '', '', '', '', number_format($balance, 2, '.', '')]);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
