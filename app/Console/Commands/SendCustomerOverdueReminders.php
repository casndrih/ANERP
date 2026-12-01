<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerInvoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendCustomerOverdueReminders extends Command
{
    protected $signature = 'anerp:send-overdue-reminders {--date= : Reminder date in YYYY-MM-DD format}';
    protected $description = 'Email overdue receivables reminders to opted-in customers.';

    public function handle(): int
    {
        $date = $this->option('date')
            ? \Illuminate\Support\Carbon::parse($this->option('date'))->toDateString()
            : now()->toDateString();

        $customers = Customer::query()
            ->where('is_active', true)
            ->where('statement_reminders_enabled', true)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('company_id')
            ->orderBy('id')
            ->get();

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($customers as $customer) {
            $lastSent = DB::table('customer_statement_reminders')
                ->where('company_id', $customer->company_id)
                ->where('customer_id', $customer->id)
                ->where('status', 'sent')
                ->max('sent_at');

            if ($lastSent && \Illuminate\Support\Carbon::parse($lastSent)
                ->gt(\Illuminate\Support\Carbon::parse($date)->subDays((int) $customer->statement_reminder_interval_days))) {
                $skipped++;
                continue;
            }

            $invoices = CustomerInvoice::query()
                ->where('company_id', $customer->company_id)
                ->where('customer_id', $customer->id)
                ->where('status', 'posted')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', $date)
                ->get();

            $overdue = $invoices->map(function ($invoice) use ($customer, $date) {
                $paid = (float) DB::table('customer_receipt_allocations')
                    ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_allocations.customer_receipt_id')
                    ->where('customer_receipts.company_id', $customer->company_id)
                    ->where('customer_receipts.customer_id', $customer->id)
                    ->where('customer_receipts.status', 'posted')
                    ->where('customer_receipts.receipt_date', '<=', $date)
                    ->where('customer_receipt_allocations.customer_invoice_id', $invoice->id)
                    ->sum('customer_receipt_allocations.amount');
                $withheld = (float) DB::table('customer_gst_withholding_certificates')
                    ->where('company_id', $customer->company_id)->where('customer_id', $customer->id)
                    ->where('customer_invoice_id', $invoice->id)->where('status', 'verified')
                    ->whereDate('withholding_date', '<=', $date)->sum('withheld_amount');
                $credits = (float) DB::table('customer_credit_notes')
                    ->where('company_id', $customer->company_id)
                    ->where('customer_id', $customer->id)
                    ->where('customer_invoice_id', $invoice->id)
                    ->where('status', 'posted')
                    ->whereDate('credit_note_date', '<=', $date)
                    ->sum('amount');
                return [
                    'invoice' => $invoice,
                    'balance' => round((float) $invoice->amount - $paid - $credits - $withheld, 2),
                ];
            })->filter(fn (array $row) => $row['balance'] > 0.009)->values();

            if ($overdue->isEmpty()) {
                $skipped++;
                continue;
            }

            $amount = round((float) $overdue->sum('balance'), 2);
            DB::table('customer_statement_reminders')->updateOrInsert(
                [
                    'company_id' => $customer->company_id,
                    'customer_id' => $customer->id,
                    'reminder_date' => $date,
                ],
                [
                    'recipient_email' => $customer->email,
                    'overdue_invoice_count' => $overdue->count(),
                    'overdue_amount' => $amount,
                    'status' => 'pending',
                    'failure_reason' => null,
                    'sent_at' => null,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
            $reminderId = DB::table('customer_statement_reminders')
                ->where('company_id', $customer->company_id)
                ->where('customer_id', $customer->id)
                ->where('reminder_date', $date)
                ->value('id');

            $lines = $overdue->map(function (array $row) {
                $invoice = $row['invoice'];
                return sprintf(
                    '%s | Due %s | Outstanding PGK %s',
                    $invoice->invoice_number,
                    $invoice->due_date->toDateString(),
                    number_format($row['balance'], 2)
                );
            })->implode("\n");

            $body = "Dear {$customer->name},\n\nOur records show the following overdue invoice balance(s):\n\n"
                . $lines . "\n\nTotal overdue: PGK " . number_format($amount, 2)
                . "\n\nPlease arrange payment or contact our accounts team if you believe this statement is incorrect.\n\n"
                . "This is an automated reminder. Please do not reply to this email.";

            try {
                Mail::raw($body, function ($message) use ($customer) {
                    $message->to($customer->email, $customer->name)
                        ->subject('Overdue payment reminder');
                });
                DB::table('customer_statement_reminders')->where('id', $reminderId)->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'updated_at' => now(),
                ]);
                $sent++;
            } catch (Throwable $exception) {
                DB::table('customer_statement_reminders')->where('id', $reminderId)->update([
                    'status' => 'failed',
                    'failure_reason' => mb_substr($exception->getMessage(), 0, 4000),
                    'updated_at' => now(),
                ]);
                report($exception);
                $failed++;
            }
        }

        $this->info("Overdue reminders: {$sent} sent, {$skipped} skipped, {$failed} failed.");
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
