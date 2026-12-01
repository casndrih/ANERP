<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ForeignExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_exchange_rate_requires_independent_approval_and_is_company_scoped(): void
    {
        [$company, $creator, $approver] = $this->fixture('FX-A');
        $payload = ['quote_currency' => 'usd', 'rate' => '3.8500000000', 'effective_date' => '2026-11-29', 'source' => 'Bank published quote'];

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('finance.fx-rates.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $rate = \Illuminate\Support\Facades\DB::table('foreign_exchange_rates')->where('company_id', $company->id)->first();
        self::assertNotNull($rate);
        self::assertSame('USD', $rate->quote_currency);
        self::assertSame('3.8500000000', $rate->rate);
        self::assertSame('pending', $rate->status);

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('finance.fx-rates.approve', $rate->id))->assertForbidden();

        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('finance.fx-rates.approve', $rate->id))->assertRedirect()->assertSessionHasNoErrors();

        self::assertDatabaseHas('foreign_exchange_rates', [
            'id' => $rate->id, 'company_id' => $company->id, 'status' => 'approved',
            'created_by' => $creator->id, 'approved_by' => $approver->id,
        ]);

        [$otherCompany, $otherUser] = $this->fixture('FX-B');
        $this->actingAs($otherUser)->withSession($this->sessionData($otherCompany, $otherUser))
            ->post(route('finance.fx-rates.approve', $rate->id))->assertNotFound();
    }

    public function test_base_currency_and_invalid_exchange_rates_are_rejected(): void
    {
        [$company, $creator] = $this->fixture('FX-C');
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->from(route('finance.fx-rates.index'))
            ->post(route('finance.fx-rates.store'), [
                'quote_currency' => 'PGK', 'rate' => 1, 'effective_date' => '2026-11-29', 'source' => 'Internal',
            ])->assertRedirect()->assertSessionHasErrors('quote_currency');

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->from(route('finance.fx-rates.index'))
            ->post(route('finance.fx-rates.store'), [
                'quote_currency' => 'USD', 'rate' => 0, 'effective_date' => '2026-11-29', 'source' => 'Internal',
            ])->assertRedirect()->assertSessionHasErrors('rate');
    }

    private function fixture(string $prefix): array
    {
        $company = Company::create(['name' => $prefix.' Company', 'is_active' => true]);
        $creator = $this->owner($company, strtolower($prefix).'-creator');
        $approver = $this->owner($company, strtolower($prefix).'-approver');
        return [$company, $creator, $approver];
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
