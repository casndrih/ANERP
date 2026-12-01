<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerCreditNote;
use App\Models\CustomerInvoice;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CustomerStatementController extends Controller
{
    public function download(Request $request, int $customer)
    {
        [$account, $entries, $period, $opening, $balance] = $this->statement($request, $customer);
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
                fputcsv($out, [$entry['date'], $entry['reference'], $entry['type'], $entry['description'],
                    number_format($entry['debit'], 2, '.', ''), number_format($entry['credit'], 2, '.', ''),
                    number_format($entry['balance'], 2, '.', '')]);
            }
            fputcsv($out, []);
            fputcsv($out, ['Closing balance', '', '', '', '', '', number_format($balance, 2, '.', '')]);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function pdf(Request $request, int $customer)
    {
        [$account, $entries, $period, $opening, $balance] = $this->statement($request, $customer);
        $lines = [
            'ANERP CUSTOMER STATEMENT',
            'Customer: ' . $account->code . ' - ' . $account->name,
            'TIN: ' . ($account->tin ?? '—'),
            'Period: ' . ($period['from'] ?? 'All history') . ' to ' . ($period['to'] ?? 'Current'),
            'Opening balance (PGK): ' . number_format($opening, 2),
            'Date       Reference              Type                 Debit       Credit      Balance',
            str_repeat('-', 94),
        ];
        foreach ($entries as $entry) {
            $lines[] = sprintf('%-10s %-22s %-20s %10s %10s %11s',
                $entry['date'], substr($entry['reference'], 0, 22), substr($entry['type'], 0, 20),
                number_format($entry['debit'], 2), number_format($entry['credit'], 2), number_format($entry['balance'], 2));
            if ($entry['description']) $lines[] = '  ' . substr($entry['description'], 0, 100);
        }
        $lines[] = str_repeat('-', 94);
        $lines[] = 'CLOSING BALANCE (PGK): ' . number_format($balance, 2);
        $pdf = $this->makePdf($lines);
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="customer-statement-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $account->code) . '.pdf"',
        ]);
    }

    public function email(Request $request, int $customer)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $account = Customer::query()->where('company_id', $companyId)->where('is_active', true)->findOrFail($customer);
        $data = $request->validate([
            'recipient_email' => ['required','email','max:255'],
            'from' => ['nullable','date'],
            'to' => ['nullable','date','after_or_equal:from'],
        ]);
        $period = ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null];
        $deliveryId = DB::table('customer_statement_deliveries')->insertGetId([
            'company_id' => $companyId, 'customer_id' => $account->id,
            'recipient_email' => $data['recipient_email'], 'period_from' => $period['from'],
            'period_to' => $period['to'], 'status' => 'pending',
            'sent_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            [$account, $entries, $period, $opening, $balance] = $this->statement($request, $customer);
            $lines = ['ANERP CUSTOMER STATEMENT', 'Customer: ' . $account->code . ' - ' . $account->name,
                'Period: ' . ($period['from'] ?? 'All history') . ' to ' . ($period['to'] ?? 'Current'),
                'Opening balance (PGK): ' . number_format($opening, 2)];
            foreach ($entries as $entry) $lines[] = $entry['date'] . ' | ' . $entry['reference'] . ' | ' . $entry['type'] .
                ' | Dr ' . number_format($entry['debit'], 2) . ' | Cr ' . number_format($entry['credit'], 2) .
                ' | Bal ' . number_format($entry['balance'], 2);
            $lines[] = 'Closing balance (PGK): ' . number_format($balance, 2);
            $pdf = $this->makePdf($lines);
            Mail::raw('Please find attached your ANERP customer statement. Closing balance: PGK ' . number_format($balance, 2), function ($message) use ($data, $account, $pdf) {
                $message->to($data['recipient_email'])
                    ->subject('Customer statement - ' . $account->code)
                    ->attachData($pdf, 'customer-statement-' . $account->code . '.pdf', ['mime' => 'application/pdf']);
            });
            DB::table('customer_statement_deliveries')->where('id', $deliveryId)->update([
                'status' => 'sent', 'sent_at' => now(), 'updated_at' => now(),
            ]);
            return back()->with('status', 'Customer statement emailed successfully.');
        } catch (Throwable $exception) {
            DB::table('customer_statement_deliveries')->where('id', $deliveryId)->update([
                'status' => 'failed', 'failure_reason' => mb_substr($exception->getMessage(), 0, 2000), 'updated_at' => now(),
            ]);
            return back()->withErrors(['statement_email' => 'Statement email failed. See delivery history for the recorded reason.']);
        }
    }

    public function history(Request $request, int $customer)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $account = Customer::query()->where('company_id', $companyId)->findOrFail($customer);
        $deliveries = DB::table('customer_statement_deliveries')
            ->where('company_id', $companyId)->where('customer_id', $account->id)
            ->orderByDesc('created_at')->paginate(20);
        return view('finance.customer-statements.history', compact('account', 'deliveries'));
    }

    private function statement(Request $request, int $customer): array
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $period = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $account = Customer::query()->where('company_id', $companyId)->where('is_active', true)->findOrFail($customer);
        $invoices = CustomerInvoice::query()->where('company_id', $companyId)->where('customer_id', $account->id)
            ->where('status', 'posted')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['id', 'invoice_number', 'invoice_date', 'description', 'amount', 'currency']);
        $receipts = DB::table('customer_receipt_allocations')
            ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'customer_receipt_allocations.customer_invoice_id')
            ->where('customer_receipts.company_id', $companyId)->where('customer_receipts.customer_id', $account->id)
            ->where('customer_invoices.customer_id', $account->id)->where('customer_invoices.company_id', $companyId)
            ->where('customer_invoices.status', 'posted')->where('customer_receipts.status', 'posted')
            ->when($branchId, fn ($q) => $q->where('customer_receipts.branch_id', $branchId)->where('customer_invoices.branch_id', $branchId))
            ->get(['customer_receipts.id', 'customer_receipts.receipt_number', 'customer_receipts.receipt_date',
                'customer_receipts.description', 'customer_receipt_allocations.amount', 'customer_receipts.currency']);
        $credits = CustomerCreditNote::query()->where('company_id', $companyId)->where('customer_id', $account->id)
            ->where('status', 'posted')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['credit_note_number', 'credit_note_date', 'description', 'amount', 'currency']);
        $withholdings = DB::table('customer_gst_withholding_certificates')->where('company_id', $companyId)
            ->where('customer_id', $account->id)->where('status', 'verified')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['certificate_number', 'withholding_date', 'withheld_amount']);
        $entries = collect();
        foreach ($invoices as $invoice) $entries->push([
            'date' => $invoice->invoice_date->toDateString(), 'reference' => $invoice->invoice_number,
            'type' => 'Invoice', 'description' => $invoice->description, 'debit' => (float) $invoice->amount,
            'credit' => 0.0, 'currency' => $invoice->currency,
        ]);
        foreach ($receipts as $receipt) $entries->push([
            'date' => $receipt->receipt_date, 'reference' => $receipt->receipt_number,
            'type' => 'Receipt allocation', 'description' => $receipt->description,
            'debit' => 0.0, 'credit' => (float) $receipt->amount, 'currency' => $receipt->currency,
        ]);
        foreach ($withholdings as $certificate) $entries->push([
            'date' => $certificate->withholding_date, 'reference' => $certificate->certificate_number,
            'type' => 'GST withholding (Section 65A)', 'description' => 'Customer GST withheld at source',
            'debit' => 0.0, 'credit' => (float) $certificate->withheld_amount, 'currency' => 'PGK',
        ]);
        foreach ($credits as $credit) $entries->push([
            'date' => $credit->credit_note_date->toDateString(), 'reference' => $credit->credit_note_number,
            'type' => 'Credit note', 'description' => $credit->description, 'debit' => 0.0,
            'credit' => (float) $credit->amount, 'currency' => $credit->currency,
        ]);
        $entries = $entries->sortBy(['date', 'reference'])->values();
        $opening = $period['from'] ?? null
            ? round((float) $entries->filter(fn ($entry) => $entry['date'] < $period['from'])->sum(fn ($entry) => $entry['debit'] - $entry['credit']), 2) : 0.0;
        $entries = $entries->when($period['from'] ?? null, fn ($rows, $date) => $rows->filter(fn ($entry) => $entry['date'] >= $date))
            ->when($period['to'] ?? null, fn ($rows, $date) => $rows->filter(fn ($entry) => $entry['date'] <= $date))->values();
        $balance = $opening;
        $entries = $entries->map(function (array $entry) use (&$balance): array {
            $balance = round($balance + $entry['debit'] - $entry['credit'], 2);
            $entry['balance'] = $balance;
            return $entry;
        });
        return [$account, $entries, $period, $opening, $balance];
    }

    private function makePdf(array $lines): string
    {
        $chunks = array_chunk($lines, 48);
        if (!$chunks) $chunks = [[]];
        $objects = [];
        $pageIds = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';
        foreach ($chunks as $index => $chunk) {
            $pageId = 4 + ($index * 2);
            $streamId = $pageId + 1;
            $pageIds[] = $pageId . ' 0 R';
            $commands = "BT\n/F1 8 Tf\n36 806 Td\n11 TL\n";
            foreach ($chunk as $line) {
                $line = preg_replace('/[^\x20-\x7E]/', '?', (string) $line);
                $line = substr($line, 0, 115);
                $line = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
                $commands .= '(' . $line . ") Tj\nT*\n";
            }
            $commands .= "ET";
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $streamId . ' 0 R >>';
            $objects[$streamId] = "<< /Length " . strlen($commands) . " >>\nstream\n" . $commands . "\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageIds) . '] /Count ' . count($pageIds) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $max = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        $pdf .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}
