<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CustomerDebitNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_debit_note_posts_ar_other_income_and_output_gst_and_updates_gst_summary(): void
    {
        [$company,$branch,$customer,$invoice,$creator,$approver,$ar,$income,$output] = $this->fixture();
        $invoice->update(['amount'=>110,'net_amount'=>100,'gst_treatment'=>'standard','gst_rate'=>10,'gst_amount'=>10]);
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.debit-notes.store'),[
                'invoice_id'=>$invoice->id,'debit_note_number'=>'DN-GST-001','debit_note_date'=>'2026-11-20',
                'description'=>'Additional service charge','amount'=>55,
            ])->assertRedirect()->assertSessionHasNoErrors();
        $note=DB::table('customer_debit_notes')->where('debit_note_number','DN-GST-001')->first();
        self::assertNotNull($note);
        self::assertSame(50.0,(float)$note->net_amount);
        self::assertSame(5.0,(float)$note->gst_amount);
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.debit-notes.post',$note->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_debit_notes',['id'=>$note->id,'status'=>'posted']);
        $this->assertDatabaseHas('journal_lines',['account_id'=>$ar->id,'debit'=>'55.00','credit'=>'0.00']);
        $this->assertDatabaseHas('journal_lines',['account_id'=>$income->id,'debit'=>'0.00','credit'=>'50.00']);
        $this->assertDatabaseHas('journal_lines',['account_id'=>$output->id,'debit'=>'0.00','credit'=>'5.00']);
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->get(route('finance.gst-summary',['from'=>'2026-11-01','to'=>'2026-11-30']))
            ->assertOk()->assertSee('K 150.00')->assertSee('K 15.00');
    }

    public function test_debit_note_creator_cannot_post_and_cancelled_draft_is_not_postable(): void
    {
        [$company,$branch,$customer,$invoice,$creator,$approver] = $this->fixture();
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.debit-notes.store'),[
                'invoice_id'=>$invoice->id,'debit_note_number'=>'DN-CANCEL-001','debit_note_date'=>'2026-11-20',
                'description'=>'Test charge','amount'=>20,
            ])->assertRedirect()->assertSessionHasNoErrors();
        $note=DB::table('customer_debit_notes')->where('debit_note_number','DN-CANCEL-001')->first();
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.debit-notes.post',$note->id))->assertForbidden();
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.debit-notes.cancel',$note->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_debit_notes',['id'=>$note->id,'status'=>'cancelled']);
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))
            ->post(route('finance.debit-notes.post',$note->id))->assertStatus(409);
    }

    private function fixture(): array
    {
        $company=Company::create(['name'=>'Debit note Co','is_active'=>true]);
        $branch=Branch::create(['company_id'=>$company->id,'code'=>'LAE','name'=>'Lae','is_active'=>true]);
        $creator=$this->owner($company,'debit-creator');
        $approver=$this->owner($company,'debit-approver');
        $ar=Account::create(['company_id'=>$company->id,'account_code'=>'1100','name'=>'Accounts receivable','account_type'=>'asset','normal_balance'=>'debit','is_control_account'=>true,'is_active'=>true]);
        $income=Account::create(['company_id'=>$company->id,'account_code'=>'4100','name'=>'Other income','account_type'=>'income','normal_balance'=>'credit','is_control_account'=>false,'is_active'=>true]);
        $output=Account::create(['company_id'=>$company->id,'account_code'=>'2100','name'=>'GST output','account_type'=>'liability','normal_balance'=>'credit','is_control_account'=>false,'is_active'=>true]);
        $revenue=Account::create(['company_id'=>$company->id,'account_code'=>'4000','name'=>'Sales revenue','account_type'=>'income','normal_balance'=>'credit','is_control_account'=>false,'is_active'=>true]);
        $customer=Customer::create(['company_id'=>$company->id,'code'=>'CUST-DN','name'=>'Debit customer','is_active'=>true]);
        $invoice=CustomerInvoice::create([
            'company_id'=>$company->id,'branch_id'=>$branch->id,'customer_id'=>$customer->id,'revenue_account_id'=>$revenue->id,
            'invoice_number'=>'INV-DN-001','invoice_date'=>'2026-11-01','due_date'=>'2026-11-30',
            'amount'=>100,'currency'=>'PGK','description'=>'Source invoice','status'=>'posted',
            'gst_treatment'=>'standard','gst_rate'=>10,'gst_amount'=>0,'net_amount'=>100,
            'created_by'=>$creator->id,'posted_by'=>$approver->id,'posted_at'=>now(),
        ]);
        return [$company,$branch,$customer,$invoice,$creator,$approver,$ar,$income,$output];
    }

    private function owner(Company $company,string $name): User
    {
        $user=User::create(['name'=>$name,'email'=>$name.'-'.uniqid().'@example.test','password'=>'password']);
        $user->forceFill(['mfa_enabled_at'=>now(),'mfa_secret'=>'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id,['role_code'=>'owner','is_active'=>true]);
        return $user;
    }

    private function sessionData(Company $company,User $user): array
    {
        return ['active_company_id'=>$company->id,'mfa_verified_user_id'=>$user->id];
    }
}
