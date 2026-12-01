<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GstReturnTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciled_return_requires_independent_approval_and_filing_then_is_locked(): void
    {
        [$company, $preparer, $approver] = $this->fixture();
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $return = DB::table('gst_returns')->first();
        self::assertSame('draft', $return->status);
        self::assertSame('2026-12-21', $return->due_date);
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-returns.approve', $return->id))->assertForbidden();
        $this->actingAs($approver)->withSession($this->testSession($company, $approver))
            ->post(route('finance.gst-returns.approve', $return->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($approver)->withSession($this->testSession($company, $approver))
            ->post(route('finance.gst-returns.file', $return->id), ['filing_reference' => 'IRC-ACK-2026-11'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('gst_returns', ['id' => $return->id, 'status' => 'filed', 'filing_reference' => 'IRC-ACK-2026-11']);
        $this->actingAs($approver)->withSession($this->testSession($company, $approver))
            ->post(route('finance.gst-returns.approve', $return->id))->assertStatus(409);
    }

    public function test_ledger_mismatch_blocks_approval_and_duplicate_period_is_rejected(): void
    {
        [$company, $preparer, $approver, $branch] = $this->fixture(true);
        $output = Account::create(['company_id' => $company->id, 'account_code' => '2100', 'name' => 'GST output', 'account_type' => 'liability', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        $sales = Account::create(['company_id' => $company->id, 'account_code' => '4000', 'name' => 'Sales', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        $journal = JournalEntry::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'journal_number' => 'GST-TEST-1', 'journal_date' => '2026-11-10', 'source' => 'manual', 'status' => 'posted', 'description' => 'Unmatched GST', 'created_by' => $preparer->id, 'posted_by' => $approver->id, 'posted_at' => now()]);
        JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $sales->id, 'description' => 'Sales', 'debit' => 10, 'credit' => 0]);
        JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $output->id, 'description' => 'GST', 'debit' => 0, 'credit' => 10]);

        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $return = DB::table('gst_returns')->first();
        self::assertSame('mismatch', $return->reconciliation_status);
        $this->actingAs($approver)->withSession($this->testSession($company, $approver))
            ->post(route('finance.gst-returns.approve', $return->id))->assertStatus(422);
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])
            ->assertSessionHasErrors('period_from');
    }

    public function test_quarterly_period_requires_exact_calendar_quarter(): void
    {
        [$company, $preparer] = $this->fixture();
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->from(route('finance.gst-returns.index'))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'quarterly', 'period_from' => '2026-10-01', 'period_to' => '2026-12-30'])
            ->assertSessionHasErrors('frequency');
    }


    public function test_g1_lines_and_provincial_allocation_keep_section65a_credit_separate(): void
    {
        [$company, $preparer, $approver, $branch] = $this->fixture(true);
        $company->forceFill(['gst_registered' => true])->save();
        $customer = Customer::create(['company_id' => $company->id, 'code' => 'GST-RET-CUST', 'name' => 'GST return customer', 'is_active' => true]);
        $ar = Account::create(['company_id' => $company->id, 'account_code' => '1100', 'name' => 'AR', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => true, 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'account_code' => '4000', 'name' => 'Sales', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        $output = Account::create(['company_id' => $company->id, 'account_code' => '2100', 'name' => 'GST output', 'account_type' => 'liability', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        CustomerInvoice::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'revenue_account_id' => $revenue->id,
            'invoice_number' => 'GST-RET-INV-1', 'invoice_date' => '2026-11-12', 'due_date' => '2026-11-30',
            'amount' => 110, 'currency' => 'PGK', 'description' => 'Taxable sale', 'status' => 'posted',
            'gst_treatment' => 'standard', 'gst_rate' => 10, 'net_amount' => 100, 'gst_amount' => 10,
            'created_by' => $preparer->id, 'posted_by' => $approver->id, 'posted_at' => now(),
        ]);
        $journal = JournalEntry::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'journal_number' => 'GST-RET-JE-1', 'journal_date' => '2026-11-12', 'source' => 'customer_invoice', 'status' => 'posted', 'description' => 'GST sale', 'posted_by' => $approver->id, 'posted_at' => now()]);
        DB::table('customer_gst_withholding_certificates')->insert([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
            'customer_invoice_id' => DB::table('customer_invoices')->where('invoice_number', 'GST-RET-INV-1')->value('id'),
            'certificate_number' => 'S65A-CERT-001', 'withholding_date' => '2026-11-20',
            'withheld_amount' => 2, 'evidence_reference' => 'certificate-file-001.pdf',
            'status' => 'verified', 'created_by' => $preparer->id, 'verified_by' => $approver->id,
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $ar->id, 'description' => 'AR', 'debit' => 110, 'credit' => 0]);
        JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $revenue->id, 'description' => 'Revenue', 'debit' => 0, 'credit' => 100]);
        JournalLine::create(['journal_entry_id' => $journal->id, 'account_id' => $output->id, 'description' => 'Output GST', 'debit' => 0, 'credit' => 10]);

        $payload = ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30',
            'province_sales' => ['Morobe' => '110.00']];
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-returns.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $return = DB::table('gst_returns')->first();
        self::assertSame('reconciled', $return->reconciliation_status);
        self::assertSame('10.00', $return->output_gst);
        self::assertSame('0.00', $return->input_gst);
        self::assertSame('10.00', $return->net_payable);
        self::assertSame('2.00', $return->section65a_credit);
        self::assertSame('8.00', $return->net_after_section65a_credit);
        $summary = json_decode($return->summary_snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals(110.0, (float) $summary['g1_line_5_taxable_sales_pgk']);
        self::assertEquals(10.0, (float) $summary['g1_line_6_output_debits_pgk']);
        self::assertEquals(10.0, (float) $summary['g1_line_15_gst_payable_refundable_pgk']);
        self::assertEquals(2.0, (float) $summary['g1_line_16_section65a_credit_pgk']);
        $province = json_decode($return->province_schedule, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Morobe', $province[0]['province']);
        self::assertEquals(10.0, (float) $province[0]['gst_allocated']);
    }

    public function test_g1_provincial_sales_must_reconcile_to_taxable_sales(): void
    {
        [$company, $preparer, $approver, $branch] = $this->fixture(true);
        $company->forceFill(['gst_registered' => true])->save();
        $customer = Customer::create(['company_id' => $company->id, 'code' => 'GST-RET-CUST2', 'name' => 'GST return customer 2', 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'account_code' => '4000', 'name' => 'Sales', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        CustomerInvoice::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'revenue_account_id' => $revenue->id,
            'invoice_number' => 'GST-RET-INV-2', 'invoice_date' => '2026-11-12', 'due_date' => '2026-11-30',
            'amount' => 110, 'currency' => 'PGK', 'description' => 'Taxable sale', 'status' => 'posted',
            'gst_treatment' => 'standard', 'gst_rate' => 10, 'net_amount' => 100, 'gst_amount' => 10,
            'created_by' => $preparer->id, 'posted_by' => $approver->id, 'posted_at' => now(),
        ]);
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->from(route('finance.gst-returns.index'))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'province_sales' => ['Morobe' => '100.00']])
            ->assertSessionHasErrors('province_sales');
    }


    public function test_deferred_import_line_requires_active_irc_company_authorisation_and_exact_reference(): void
    {
        [$company, $preparer] = $this->fixture();
        $payload = ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30',
            'deferred_import_liability' => '10.00', 'adjustment_evidence_reference' => 'IRC-DEF-001'];
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->from(route('finance.gst-returns.index'))
            ->post(route('finance.gst-returns.store'), $payload)->assertStatus(422);
        $company->forceFill([
            'gst_deferral_approved' => true, 'gst_deferral_approval_reference' => 'IRC-DEF-APPROVED-001',
            'gst_deferral_effective_from' => '2026-01-01', 'gst_deferral_effective_to' => '2026-12-31',
        ])->save();
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->from(route('finance.gst-returns.index'))
            ->post(route('finance.gst-returns.store'), $payload)->assertStatus(422);
        $payload['adjustment_evidence_reference'] = 'IRC-DEF-APPROVED-001';
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-returns.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $return = DB::table('gst_returns')->first();
        self::assertSame('10.00', $return->deferred_import_liability);
        self::assertSame('10.00', $return->output_gst);
        self::assertSame('10.00', $return->input_gst);
        self::assertSame('0.00', $return->net_payable);
    }


    public function test_section65a_certificate_requires_independent_verification_and_invoice_gst_cap(): void
    {
        [$company, $preparer, $approver, $branch] = $this->fixture(true);
        Account::create(['company_id' => $company->id, 'account_code' => '1100', 'name' => 'Accounts receivable', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_control_account' => true, 'is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'code' => 'S65A-CUST', 'name' => 'Withholding customer', 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'account_code' => '4000', 'name' => 'Sales', 'account_type' => 'income', 'normal_balance' => 'credit', 'is_control_account' => false, 'is_active' => true]);
        $invoice = CustomerInvoice::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'revenue_account_id' => $revenue->id,
            'invoice_number' => 'S65A-INV-1', 'invoice_date' => '2026-11-12', 'due_date' => '2026-11-30',
            'amount' => 110, 'currency' => 'PGK', 'description' => 'Withheld sale', 'status' => 'posted',
            'gst_treatment' => 'standard', 'gst_rate' => 10, 'net_amount' => 100, 'gst_amount' => 10,
            'created_by' => $preparer->id, 'posted_by' => $approver->id, 'posted_at' => now(),
        ]);
        $payload = ['customer_id' => $customer->id, 'customer_invoice_id' => $invoice->id,
            'certificate_number' => 'S65A-001', 'withholding_date' => '2026-11-20',
            'withheld_amount' => '6.00', 'evidence_reference' => 'irc-certificate-001.pdf'];
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-withholding.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $certificate = DB::table('customer_gst_withholding_certificates')->where('certificate_number', 'S65A-001')->first();
        self::assertSame('draft', $certificate->status);
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->post(route('finance.gst-withholding.verify', $certificate->id))->assertForbidden();
        $this->actingAs($approver)->withSession($this->testSession($company, $approver))
            ->post(route('finance.gst-withholding.verify', $certificate->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_gst_withholding_certificates', ['id' => $certificate->id, 'status' => 'verified']);
        $certificate = DB::table('customer_gst_withholding_certificates')->find($certificate->id);
        self::assertNotNull($certificate->journal_entry_id);
        self::assertEquals(6.00, (float) DB::table('journal_lines')->where('journal_entry_id', $certificate->journal_entry_id)->where('debit', '>', 0)->value('debit'));
        self::assertEquals(6.00, (float) DB::table('journal_lines')->where('journal_entry_id', $certificate->journal_entry_id)->where('credit', '>', 0)->value('credit'));
        $this->actingAs($approver)->withSession($this->testSession($company, $approver))
            ->get(route('finance.customers.statement', $customer->id))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $payload['certificate_number'] = 'S65A-002';
        $payload['withheld_amount'] = '5.00';
        $this->actingAs($preparer)->withSession($this->testSession($company, $preparer))
            ->from(route('finance.gst-withholding.index'))
            ->post(route('finance.gst-withholding.store'), $payload)->assertSessionHasErrors('withheld_amount');

        $reverser = $this->owner($company, 'gst-return-reverser');
        $this->actingAs($reverser)->withSession($this->testSession($company, $reverser))
            ->post(route('finance.gst-withholding.reverse', $certificate->id))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_gst_withholding_certificates', [
            'id' => $certificate->id, 'status' => 'reversed',
        ]);
        self::assertNotNull(DB::table('customer_gst_withholding_certificates')->find($certificate->id)->reversal_journal_entry_id);
    }

    private function fixture(bool $withBranch = false): array
    {
        $company = Company::create(['name' => 'GST Return Co', 'is_active' => true, 'gst_registered' => true, 'gst_registration_number' => 'GST-RETURN-001']);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $preparer = $this->owner($company, 'gst-return-preparer');
        $approver = $this->owner($company, 'gst-return-approver');
        return $withBranch ? [$company, $preparer, $approver, $branch] : [$company, $preparer, $approver];
    }

    private function owner(Company $company, string $name): User
    {
        $user = User::create(['name' => $name, 'email' => $name.'-'.uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        return $user;
    }

    private function testSession(Company $company, User $user): array
    {
        return ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
    }
}
