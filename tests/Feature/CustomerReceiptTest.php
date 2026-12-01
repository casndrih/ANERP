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

final class CustomerReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_allocates_partial_invoice_payment_and_posts_unallocated_deposit(): void
    {
        [$company, $branch, $customer, $bank, $invoice, $creator, $approver, $ar, $bankLedger] = $this->fixture();

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('finance.receipts.store'), [
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'bank_account_id' => $bank->id,
                'receipt_number' => 'RCPT-001',
                'receipt_date' => '2026-11-28',
                'description' => 'Part payment',
                'amount' => 50,
                'currency' => 'PGK',
                'allocations' => [['invoice_id' => $invoice->id, 'amount' => 40]],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $receipt = CustomerReceipt::where('company_id', $company->id)->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('finance.receipts.post', $receipt->id))->assertRedirect()->assertSessionHasNoErrors();
        $receipt->refresh();

        $receipt->refresh();
        $this->assertDatabaseHas('customer_receipts', ['id' => $receipt->id, 'status' => 'posted']);
        $this->assertDatabaseHas('bank_transactions', ['bank_account_id' => $bank->id, 'journal_entry_id' => $receipt->journal_entry_id, 'direction' => 'in', 'amount' => 50]);
        $this->assertDatabaseHas('journal_lines', ['account_id' => $bankLedger->id, 'debit' => 50, 'credit' => 0]);
        $this->assertDatabaseHas('journal_lines', ['account_id' => $ar->id, 'debit' => 0, 'credit' => 40]);
        $this->assertDatabaseHas('journal_lines', ['account_id' => Account::where('company_id', $company->id)->where('account_code', '2500')->value('id'), 'debit' => 0, 'credit' => 10]);
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->get(route('finance.receipts.index'))->assertOk()->assertSee('Customer receipts');
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->get(route('reports.index', ['report' => 'receivables', 'to' => '2026-11-28']))
            ->assertOk()->assertSee('60.00');
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->get(route('reports.index', ['report' => 'receivables', 'to' => '2026-11-15']))
            ->assertOk()->assertSee('100.00');
    }

    public function test_receipt_cannot_overpay_invoice_after_prior_posted_receipts(): void
    {
        [$company, $branch, $customer, $bank, $invoice, $creator, $approver] = $this->fixture();
        $first = $this->createReceipt($company, $branch, $customer, $bank, $invoice, $creator, 'RCPT-002', 80, 80);
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('finance.receipts.post', $first->id))->assertRedirect()->assertSessionHasNoErrors();

        $second = $this->createReceipt($company, $branch, $customer, $bank, $invoice, $creator, 'RCPT-003', 30, 30);
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('finance.receipts.post', $second->id))->assertSessionHasErrors('allocations');

        $this->assertDatabaseHas('customer_receipts', ['id' => $second->id, 'status' => 'draft']);
    }

    public function test_cancelled_draft_releases_invoice_receipt_allocation(): void
    {
        [$company, $branch, $customer, $bank, $invoice, $creator, $approver] = $this->fixture();
        $payload = [
            'branch_id' => $branch->id, 'customer_id' => $customer->id, 'bank_account_id' => $bank->id,
            'receipt_date' => '2026-11-28', 'description' => 'Draft allocation', 'amount' => 60, 'currency' => 'PGK',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => 60]],
        ];
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('finance.receipts.store'), $payload + ['receipt_number' => 'RCPT-CANCEL-1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $draft = CustomerReceipt::where('receipt_number', 'RCPT-CANCEL-1')->firstOrFail();

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('finance.receipts.store'), $payload + ['receipt_number' => 'RCPT-CANCEL-2'])
            ->assertSessionHasErrors('allocations');

        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('finance.receipts.cancel', $draft->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_receipts', ['id' => $draft->id, 'status' => 'cancelled']);

        $replacementPayload = array_merge($payload, [
            'amount' => 100, 'currency' => 'PGK', 'allocations' => [['invoice_id' => $invoice->id, 'amount' => 100]],
            'description' => 'Replacement allocation',
        ]);
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('finance.receipts.store'), $replacementPayload + ['receipt_number' => 'RCPT-CANCEL-3'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $replacement = CustomerReceipt::where('receipt_number', 'RCPT-CANCEL-3')->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('finance.receipts.post', $replacement->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_receipts', ['id' => $replacement->id, 'status' => 'posted']);
    }


    public function test_foreign_currency_receipt_posts_realized_fx_gain_and_pgk_bank_value(): void
    {
        [$company, $branch, $customer, $bank, $invoice, $creator, $approver, $ar, $bankLedger] = $this->fixture();
        $invoice->update(['currency'=>'USD','currency_amount'=>100,'exchange_rate'=>3.8,'amount'=>380]);
        DB::table('foreign_exchange_rates')->insert([
            'company_id'=>$company->id,'base_currency'=>'PGK','quote_currency'=>'USD','rate'=>'4.0000000000',
            'effective_date'=>'2026-11-28','source'=>'Bank rate','status'=>'approved',
            'created_by'=>$creator->id,'approved_by'=>$approver->id,'approved_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.receipts.store'),[
                'branch_id'=>$branch->id,'customer_id'=>$customer->id,'bank_account_id'=>$bank->id,
                'receipt_number'=>'FX-RCPT-001','receipt_date'=>'2026-11-29','description'=>'USD payment',
                'amount'=>80,'currency'=>'USD','allocations'=>[['invoice_id'=>$invoice->id,'amount'=>20]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $receipt=CustomerReceipt::where('receipt_number','FX-RCPT-001')->firstOrFail();
        self::assertSame(320.0,(float)$receipt->amount);
        self::assertSame(80.0,(float)$receipt->currency_amount);
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.receipts.post',$receipt->id))->assertRedirect()->assertSessionHasNoErrors();
        $receipt->refresh();
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$receipt->journal_entry_id,'account_id'=>$bankLedger->id,'debit'=>320,'credit'=>0]);
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$receipt->journal_entry_id,'account_id'=>$ar->id,'debit'=>0,'credit'=>76]);
        $gainId=Account::where('company_id',$company->id)->where('account_code','7100')->value('id');
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$receipt->journal_entry_id,'account_id'=>$gainId,'debit'=>0,'credit'=>4]);
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$receipt->journal_entry_id,'account_id'=>Account::where('company_id',$company->id)->where('account_code','2500')->value('id'),'debit'=>0,'credit'=>240]);
    }


    public function test_posted_customer_advance_can_be_allocated_later_with_a_separate_journal(): void
    {
        [$company,$branch,$customer,$bank,$invoice,$creator,$approver,$ar] = $this->fixture();
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.receipts.store'),[
                'branch_id'=>$branch->id,'customer_id'=>$customer->id,'bank_account_id'=>$bank->id,
                'receipt_number'=>'RCPT-ADV-001','receipt_date'=>'2026-11-28','description'=>'Customer deposit',
                'amount'=>50,'currency'=>'PGK',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $receipt=CustomerReceipt::where('receipt_number','RCPT-ADV-001')->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.receipts.post',$receipt->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.receipts.allocate-advance',$receipt->id),[
                'invoice_id'=>$invoice->id,'amount'=>20,'allocation_date'=>'2026-11-29','description'=>'Apply deposit',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $allocation=DB::table('customer_receipt_allocations')->where('customer_receipt_id',$receipt->id)->first();
        self::assertSame(20.0,(float)$allocation->amount);
        self::assertNotNull($allocation->settlement_journal_entry_id);
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$allocation->settlement_journal_entry_id,'account_id'=>$ar->id,'debit'=>0,'credit'=>20]);
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$allocation->settlement_journal_entry_id,'account_id'=>Account::where('company_id',$company->id)->where('account_code','2500')->value('id'),'debit'=>20,'credit'=>0]);
    }

    public function test_posted_receipt_reversal_posts_inverse_journal_and_bank_outflow(): void
    {
        [$company,$branch,$customer,$bank,$invoice,$creator,$approver,$ar,$bankLedger] = $this->fixture();
        $receipt=$this->createReceipt($company,$branch,$customer,$bank,$invoice,$creator,'RCPT-REV-001',50,40);
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.receipts.post',$receipt->id))->assertRedirect()->assertSessionHasNoErrors();
        $receipt->refresh();
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.receipts.reverse',$receipt->id),['reversal_reason'=>'Duplicate bank receipt entry'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $receipt->refresh();
        self::assertSame('reversed',$receipt->status);
        self::assertNotNull($receipt->reversal_journal_entry_id);
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$receipt->reversal_journal_entry_id,'account_id'=>$bankLedger->id,'debit'=>0,'credit'=>50]);
        $this->assertDatabaseHas('journal_lines',['journal_entry_id'=>$receipt->reversal_journal_entry_id,'account_id'=>$ar->id,'debit'=>40,'credit'=>0]);
        $this->assertDatabaseHas('bank_transactions',['journal_entry_id'=>$receipt->reversal_journal_entry_id,'direction'=>'out','amount'=>50]);
    }

    private function fixture(): array
    {
        $company = Company::create(['name' => 'Receivables Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $creator = $this->owner($company, 'receipt-creator');
        $approver = $this->owner($company, 'receipt-approver');
        $ar = Account::create(['company_id' => $company->id, 'account_code' => '1100', 'name' => 'Accounts receivable', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => true, 'is_active' => true]);
        $bankLedger = Account::create(['company_id' => $company->id, 'account_code' => '1000', 'name' => 'Cash at bank', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => true, 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'account_code' => '4000', 'name' => 'Sales revenue', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'account_id' => $bankLedger->id, 'code' => 'BANK-1', 'name' => 'Main Bank', 'currency' => 'PGK', 'is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'code' => 'CUST-1', 'name' => 'Test Customer', 'is_active' => true]);
        $invoice = CustomerInvoice::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
            'revenue_account_id' => $revenue->id, 'invoice_number' => 'INV-'.uniqid(),
            'invoice_date' => '2026-11-01', 'due_date' => '2026-11-30', 'amount' => 100,
            'currency' => 'PGK', 'description' => 'Test invoice', 'status' => 'posted',
            'created_by' => $creator->id, 'posted_by' => $approver->id, 'posted_at' => now(),
        ]);
        return [$company, $branch, $customer, $bank, $invoice, $creator, $approver, $ar, $bankLedger];
    }

    private function createReceipt(Company $company, Branch $branch, Customer $customer, BankAccount $bank, CustomerInvoice $invoice, User $creator, string $number, float $amount, float $allocated): CustomerReceipt
    {
        $receipt = CustomerReceipt::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
            'bank_account_id' => $bank->id, 'receipt_number' => $number, 'receipt_date' => '2026-11-28',
            'description' => 'Test payment', 'amount' => $amount, 'currency' => 'PGK', 'currency_amount' => $amount, 'exchange_rate' => 1,
            'status' => 'draft', 'created_by' => $creator->id,
        ]);
        DB::table('customer_receipt_allocations')->insert([
            'customer_receipt_id' => $receipt->id, 'customer_invoice_id' => $invoice->id,
            'amount' => $allocated, 'currency_amount' => $allocated, 'receipt_base_amount' => $allocated, 'fx_difference' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $receipt;
    }

    private function owner(Company $company, string $label): User
    {
        $user = User::create(['name' => $label, 'email' => $label.'-'.uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        return $user;
    }

    private function sessionData(Company $company, User $user): array
    {
        return ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
    }
}
