<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ForeignCurrencyInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_foreign_currency_invoice_uses_approved_date_rate_and_snapshots_pgk_values(): void
    {
        [$company, $branch, $creator, $approver, $customer, $revenue] = $this->fixture();
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.tax-settings'), ['gst_registered'=>1,'gst_registration_number'=>'FX-GST-001'])
            ->assertRedirect()->assertSessionHasNoErrors();
        DB::table('foreign_exchange_rates')->insert([
            'company_id'=>$company->id,'base_currency'=>'PGK','quote_currency'=>'USD','rate'=>'3.8500000000',
            'effective_date'=>'2026-11-28','source'=>'Bank quote','status'=>'approved',
            'created_by'=>$creator->id,'approved_by'=>$approver->id,'approved_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $rateId=DB::table('foreign_exchange_rates')->where('company_id',$company->id)->value('id');

        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('finance.invoices.store'),[
                'branch_id'=>$branch->id,'customer_id'=>$customer->id,'invoice_number'=>'FX-INV-001',
                'invoice_date'=>'2026-11-29','due_date'=>'2026-12-15','revenue_account_id'=>$revenue->id,
                'amount'=>'100.00','currency'=>'USD','description'=>'Foreign currency consulting',
                'gst_treatment'=>'standard',
            ])->assertRedirect()->assertSessionHasNoErrors();

        $invoice=DB::table('customer_invoices')->where('company_id',$company->id)->where('invoice_number','FX-INV-001')->first();
        self::assertNotNull($invoice);
        self::assertSame('USD',$invoice->currency);
        self::assertSame('100.00',$invoice->currency_amount);
        self::assertSame('3.8500000000',$invoice->exchange_rate);
        self::assertSame((int)$rateId,(int)$invoice->fx_rate_id);
        self::assertSame(423.50,(float)$invoice->amount);
        self::assertSame(385.00,(float)$invoice->net_amount);
        self::assertSame(38.50,(float)$invoice->gst_amount);
    }

    public function test_foreign_currency_invoice_is_rejected_without_approved_rate_on_invoice_date(): void
    {
        [$company, $branch, $creator, $approver, $customer, $revenue] = $this->fixture();
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->from(route('finance.index'))
            ->post(route('finance.invoices.store'),[
                'branch_id'=>$branch->id,'customer_id'=>$customer->id,'invoice_number'=>'FX-INV-NORATE',
                'invoice_date'=>'2026-11-29','revenue_account_id'=>$revenue->id,
                'amount'=>'100.00','currency'=>'EUR','description'=>'No approved rate',
                'gst_treatment'=>'out_of_scope',
            ])->assertRedirect()->assertSessionHasErrors('currency');
    }

    private function fixture(): array
    {
        $company=Company::create(['name'=>'FX Invoice Co','is_active'=>true]);
        $branch=Branch::create(['company_id'=>$company->id,'code'=>'LAE','name'=>'Lae','is_active'=>true]);
        $creator=$this->owner($company,'fx-invoice-creator');
        $approver=$this->owner($company,'fx-invoice-approver');
        $customer=Customer::create(['company_id'=>$company->id,'code'=>'FX-CUST','name'=>'FX Customer','is_active'=>true]);
        $revenue=Account::create(['company_id'=>$company->id,'account_code'=>'4000','name'=>'Sales revenue','account_type'=>'income','normal_balance'=>'credit','is_control_account'=>false,'is_active'=>true]);
        return [$company,$branch,$creator,$approver,$customer,$revenue];
    }

    private function owner(Company $company,string $label): User
    {
        $user=User::create(['name'=>$label,'email'=>$label.'-'.uniqid().'@example.test','password'=>'password']);
        $user->forceFill(['mfa_enabled_at'=>now(),'mfa_secret'=>'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id,['role_code'=>'owner','is_active'=>true]);
        return $user;
    }

    private function sessionData(Company $company,User $user): array
    {
        return ['active_company_id'=>$company->id,'mfa_verified_user_id'=>$user->id];
    }
}
