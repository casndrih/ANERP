<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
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
        $this->actingAs($preparer)->withSession($this->session($company, $preparer))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $return = DB::table('gst_returns')->first();
        self::assertSame('draft', $return->status);
        self::assertSame('2026-12-21', $return->due_date);
        $this->actingAs($preparer)->withSession($this->session($company, $preparer))
            ->post(route('finance.gst-returns.approve', $return->id))->assertForbidden();
        $this->actingAs($approver)->withSession($this->session($company, $approver))
            ->post(route('finance.gst-returns.approve', $return->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($approver)->withSession($this->session($company, $approver))
            ->post(route('finance.gst-returns.file', $return->id), ['filing_reference' => 'IRC-ACK-2026-11'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('gst_returns', ['id' => $return->id, 'status' => 'filed', 'filing_reference' => 'IRC-ACK-2026-11']);
        $this->actingAs($approver)->withSession($this->session($company, $approver))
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

        $this->actingAs($preparer)->withSession($this->session($company, $preparer))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $return = DB::table('gst_returns')->first();
        self::assertSame('mismatch', $return->reconciliation_status);
        $this->actingAs($approver)->withSession($this->session($company, $approver))
            ->post(route('finance.gst-returns.approve', $return->id))->assertStatus(422);
        $this->actingAs($preparer)->withSession($this->session($company, $preparer))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'monthly', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])
            ->assertSessionHasErrors('period_from');
    }

    public function test_quarterly_period_requires_exact_calendar_quarter(): void
    {
        [$company, $preparer] = $this->fixture();
        $this->actingAs($preparer)->withSession($this->session($company, $preparer))
            ->from(route('finance.gst-returns.index'))
            ->post(route('finance.gst-returns.store'), ['frequency' => 'quarterly', 'period_from' => '2026-10-01', 'period_to' => '2026-12-30'])
            ->assertSessionHasErrors('period_to');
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

    private function session(Company $company, User $user): array
    {
        return ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
    }
}
