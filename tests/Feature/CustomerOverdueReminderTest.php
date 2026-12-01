<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class CustomerOverdueReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_sends_one_reminder_and_does_not_duplicate_same_day(): void
    {
        [$company, $customer, $invoice, $user] = $this->fixture();

        Mail::shouldReceive('raw')->once()->withArgs(function (string $body, callable $callback): bool {
            return str_contains($body, 'INV-OVERDUE')
                && str_contains($body, 'PGK 125.00');
        })->andReturnNull();

        Artisan::call('anerp:send-overdue-reminders', ['--date' => '2026-11-29']);
        Artisan::call('anerp:send-overdue-reminders', ['--date' => '2026-11-29']);

        $this->assertDatabaseHas('customer_statement_reminders', [
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'reminder_date' => '2026-11-29',
            'recipient_email' => $customer->email,
            'overdue_invoice_count' => 1,
            'overdue_amount' => 125,
            'status' => 'sent',
        ]);
        $this->assertSame(1, DB::table('customer_statement_reminders')
            ->where('company_id', $company->id)->where('customer_id', $customer->id)->count());
    }

    public function test_verified_section65a_withholding_reduces_overdue_reminder_balance(): void
    {
        [$company, $customer, $invoice, $user] = $this->fixture();
        DB::table('customer_gst_withholding_certificates')->insert([
            'company_id' => $company->id, 'customer_id' => $customer->id,
            'customer_invoice_id' => $invoice->id, 'certificate_number' => 'REM-S65A-001',
            'withholding_date' => '2026-11-25', 'withheld_amount' => 50,
            'evidence_reference' => 'certificate.pdf', 'status' => 'verified',
            'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body): bool {
            return str_contains($body, 'PGK 75.00') && !str_contains($body, 'PGK 125.00');
        })->andReturnNull();
        Artisan::call('anerp:send-overdue-reminders', ['--date' => '2026-11-29']);
        $this->assertDatabaseHas('customer_statement_reminders', [
            'company_id' => $company->id, 'customer_id' => $customer->id,
            'overdue_amount' => 75, 'status' => 'sent',
        ]);
    }

    public function test_reminders_are_opt_in_and_disabled_customers_are_not_contacted(): void
    {
        [$company, $customer] = $this->fixture(false);
        $customer->update(['statement_reminders_enabled' => false]);

        Mail::shouldReceive('raw')->never();
        Artisan::call('anerp:send-overdue-reminders', ['--date' => '2026-11-29']);

        $this->assertDatabaseMissing('customer_statement_reminders', [
            'company_id' => $company->id,
            'customer_id' => $customer->id,
        ]);
    }


    public function test_reminder_history_is_company_scoped_and_filterable(): void
    {
        [$company, $customer, , $user] = $this->fixture(false);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        DB::table('customer_statement_reminders')->insert([
            'company_id'=>$company->id,'customer_id'=>$customer->id,'reminder_date'=>'2026-11-29',
            'recipient_email'=>$customer->email,'overdue_invoice_count'=>2,'overdue_amount'=>250,
            'status'=>'failed','failure_reason'=>'SMTP unavailable','created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->actingAs($user)->withSession($this->sessionData($company,$user))
            ->get(route('finance.customer-reminders.index',['status'=>'failed']))
            ->assertOk()->assertSee('Overdue reminder history')->assertSee('SMTP unavailable')->assertSee('accounts@example.test');
    }

    private function sessionData(Company $company, User $user): array
    {
        return ['active_company_id'=>$company->id,'mfa_verified_user_id'=>$user->id];
    }

    private function fixture(bool $withInvoice = true): array
    {
        $company = Company::create(['name' => 'Reminder Co', 'is_active' => true]);
        $user = User::create([
            'name' => 'Reminder test user',
            'email' => 'reminder-test-'.uniqid().'@example.test',
            'password' => 'password',
        ]);
        $customer = Customer::create([
            'company_id' => $company->id,
            'code' => 'REM-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Reminder Customer',
            'email' => 'accounts@example.test',
            'is_active' => true,
            'statement_reminders_enabled' => true,
            'statement_reminder_interval_days' => 7,
        ]);
        if (!$withInvoice) {
            return [$company, $customer, null, $user];
        }

        $revenue = Account::create([
            'company_id' => $company->id,
            'account_code' => '4000',
            'name' => 'Sales',
            'account_type' => 'income',
            'normal_balance' => 'credit',
            'is_control_account' => false,
            'is_active' => true,
        ]);
        $invoice = CustomerInvoice::create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'revenue_account_id' => $revenue->id,
            'invoice_number' => 'INV-OVERDUE',
            'invoice_date' => '2026-11-01',
            'due_date' => '2026-11-20',
            'amount' => 125,
            'currency' => 'PGK',
            'description' => 'Overdue test invoice',
            'status' => 'posted',
            'created_by' => $user->id,
            'posted_by' => $user->id,
            'posted_at' => now(),
        ]);
        return [$company, $customer, $invoice, $user];
    }
}
