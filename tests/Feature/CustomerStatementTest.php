<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CustomerStatementTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_statement_csv_includes_posted_activity_and_period_opening_balance(): void
    {
        [$company, $branch, $customer, $user, $revenue, $bank] = $this->fixture();

        $this->invoice($company, $branch, $customer, $user, $revenue, 'INV-OLD', '2026-11-01', 100);
        $oldInvoice = CustomerInvoice::where('invoice_number', 'INV-OLD')->firstOrFail();
        $this->receipt($company, $customer, $user, $bank, $oldInvoice, 'RCPT-OLD', '2026-11-05', 20);

        $this->invoice($company, $branch, $customer, $user, $revenue, 'INV-CURRENT', '2026-11-12', 50);

        $response = $this->actingAs($user)->withSession($this->sessionData($company, $user))
            ->get(route('finance.customers.statement', ['customer' => $customer->id, 'from' => '2026-11-10', 'to' => '2026-11-30']))
            ->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Opening balance', $csv);
        $this->assertStringContainsString('80.00', $csv);
        $this->assertStringContainsString('INV-CURRENT', $csv);
        $this->assertStringNotContainsString('INV-OLD', $csv);
        $this->assertStringContainsString('130.00', $csv);
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
    }

    public function test_customer_statement_cannot_read_another_company_customer(): void
    {
        [$company, , , $user] = $this->fixture();
        $otherCompany = Company::create(['name' => 'Other Co', 'is_active' => true]);
        $otherCustomer = Customer::create(['company_id' => $otherCompany->id, 'code' => 'OTHER', 'name' => 'Other customer', 'is_active' => true]);

        $this->actingAs($user)->withSession($this->sessionData($company, $user))
            ->get(route('finance.customers.statement', $otherCustomer->id))
            ->assertNotFound();
    }


    public function test_customer_statement_pdf_download_returns_a_valid_pdf_document(): void
    {
        [$company, $branch, $customer, $user, $revenue] = $this->fixture();
        $this->invoice($company, $branch, $customer, $user, $revenue, 'INV-PDF-001', '2026-11-20', 125);
        $response = $this->actingAs($user)->withSession($this->sessionData($company, $user))
            ->get(route('finance.customers.statement.pdf', $customer->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString('INV-PDF-001', $response->getContent());
    }

    public function test_statement_delivery_history_is_company_scoped(): void
    {
        [$company, , $customer, $user] = $this->fixture();
        DB::table('customer_statement_deliveries')->insert([
            'company_id'=>$company->id,'customer_id'=>$customer->id,'recipient_email'=>'customer@example.test',
            'status'=>'failed','failure_reason'=>'SMTP unavailable','created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->actingAs($user)->withSession($this->sessionData($company, $user))
            ->get(route('finance.customers.statement.history',$customer->id))
            ->assertOk()->assertSee('Statement delivery history')->assertSee('SMTP unavailable');
        $otherCompany = Company::create(['name'=>'Isolated Statement Co','is_active'=>true]);
        $otherCustomer = Customer::create(['company_id'=>$otherCompany->id,'code'=>'OTHER-STAT','name'=>'Other statement customer','is_active'=>true]);
        $this->actingAs($user)->withSession($this->sessionData($company, $user))
            ->get(route('finance.customers.statement.history',$otherCustomer->id))->assertNotFound();
    }

    private function fixture(): array
    {
        $company = Company::create(['name' => 'Statement Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $user = User::create(['name' => 'Statement owner', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'code' => 'CUST-STAT', 'name' => 'Statement customer', 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'account_code' => '4000', 'name' => 'Sales', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        $bankLedger = Account::create(['company_id' => $company->id, 'account_code' => '1000', 'name' => 'Bank', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => true, 'is_active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'account_id' => $bankLedger->id, 'code' => 'BANK-STAT', 'name' => 'Main bank', 'currency' => 'PGK', 'is_active' => true]);
        return [$company, $branch, $customer, $user, $revenue, $bank];
    }

    private function invoice(Company $company, Branch $branch, Customer $customer, User $user, Account $revenue, string $number, string $date, float $amount): CustomerInvoice
    {
        return CustomerInvoice::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
            'revenue_account_id' => $revenue->id, 'invoice_number' => $number,
            'invoice_date' => $date, 'due_date' => $date, 'amount' => $amount, 'currency' => 'PGK',
            'description' => 'Statement test invoice', 'status' => 'posted',
            'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(),
        ]);
    }

    private function receipt(Company $company, Customer $customer, User $user, BankAccount $bank, CustomerInvoice $invoice, string $number, string $date, float $allocated): void
    {
        $receipt = CustomerReceipt::create([
            'company_id' => $company->id, 'branch_id' => $bank->branch_id, 'customer_id' => $customer->id,
            'bank_account_id' => $bank->id, 'receipt_number' => $number, 'receipt_date' => $date,
            'description' => 'Statement test receipt', 'amount' => $allocated, 'currency' => 'PGK',
            'status' => 'posted', 'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(),
        ]);
        DB::table('customer_receipt_allocations')->insert([
            'customer_receipt_id' => $receipt->id, 'customer_invoice_id' => $invoice->id,
            'amount' => $allocated, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sessionData(Company $company, User $user): array
    {
        return ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
    }
}
