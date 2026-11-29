<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WarehouseTransferDispatchReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_moves_stock_only_after_dispatch_and_independent_receipt(): void
    {
        [$company,$branch,$source,$destination,$product,$creator,$dispatcher,$receiver] = $this->fixture();
        InventoryLedger::record($company->id,$source->id,$product->id,'opening',10,4,$creator->id,'transfer_test_opening');

        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('inventory.movements.transfer'),[
            'from_warehouse_id'=>$source->id,'to_warehouse_id'=>$destination->id,
            'product_id'=>$product->id,'quantity'=>6,'unit_cost'=>4,'notes'=>'Inter-branch replenishment',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $transfer=DB::table('stock_transfers')->where('company_id',$company->id)->first();
        $this->assertSame('pending_dispatch',$transfer->status);
        $this->assertSame(10.0,InventoryLedger::onHand($company->id,$source->id,$product->id));
        $this->assertSame(0.0,InventoryLedger::onHand($company->id,$destination->id,$product->id));

        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))
            ->post(route('inventory.transfers.dispatch',$transfer->id))->assertSessionHasErrors('transfer');

        $this->actingAs($dispatcher)->withSession($this->sessionData($company,$dispatcher))
            ->post(route('inventory.transfers.dispatch',$transfer->id))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(4.0,InventoryLedger::onHand($company->id,$source->id,$product->id));
        $this->assertSame(0.0,InventoryLedger::onHand($company->id,$destination->id,$product->id));

        $this->actingAs($dispatcher)->withSession($this->sessionData($company,$dispatcher))
            ->post(route('inventory.transfers.receive',$transfer->id),['received_quantity'=>6])
            ->assertSessionHasErrors('transfer');

        $this->actingAs($receiver)->withSession($this->sessionData($company,$receiver))
            ->post(route('inventory.transfers.receive',$transfer->id),['received_quantity'=>5])
            ->assertSessionHasErrors('discrepancy_notes');

        $this->actingAs($receiver)->withSession($this->sessionData($company,$receiver))
            ->post(route('inventory.transfers.receive',$transfer->id),[
                'received_quantity'=>5,'discrepancy_notes'=>'One unit missing on arrival; incident recorded.',
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(5.0,InventoryLedger::onHand($company->id,$destination->id,$product->id));
        $this->assertDatabaseHas('stock_transfers',[
            'id'=>$transfer->id,'status'=>'received_with_discrepancy',
            'received_quantity'=>5,'received_by'=>$receiver->id,
        ]);
        $this->assertSame(2,DB::table('stock_movements')->where('reference_type','stock_transfer')->where('reference_id',$transfer->id)->count());
    }

    public function test_receipt_cannot_exceed_dispatched_quantity(): void
    {
        [$company,$branch,$source,$destination,$product,$creator,$dispatcher,$receiver] = $this->fixture();
        InventoryLedger::record($company->id,$source->id,$product->id,'opening',5,2,$creator->id,'transfer_test_opening');
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('inventory.movements.transfer'),[
            'from_warehouse_id'=>$source->id,'to_warehouse_id'=>$destination->id,
            'product_id'=>$product->id,'quantity'=>3,'unit_cost'=>2,
        ])->assertRedirect();
        $transfer=DB::table('stock_transfers')->where('company_id',$company->id)->first();
        $this->actingAs($dispatcher)->withSession($this->sessionData($company,$dispatcher))
            ->post(route('inventory.transfers.dispatch',$transfer->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($receiver)->withSession($this->sessionData($company,$receiver))
            ->post(route('inventory.transfers.receive',$transfer->id),['received_quantity'=>4])
            ->assertSessionHasErrors('received_quantity');
        $this->assertSame(0.0,InventoryLedger::onHand($company->id,$destination->id,$product->id));
    }


    public function test_reconciliation_filters_apply_to_page_and_csv_export(): void
    {
        [$company, $branch, $source, $destination, $product, $creator] = $this->fixture();
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('inventory.movements.transfer'), [
                'from_warehouse_id' => $source->id,
                'to_warehouse_id' => $destination->id,
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_cost' => 2,
            ])->assertRedirect()->assertSessionHasNoErrors();

        $transfer = DB::table('stock_transfers')->where('company_id', $company->id)->first();
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->get(route('inventory.transfers.reconciliation', ['status' => 'pending_dispatch']))
            ->assertOk()
            ->assertViewHas('transfers', fn ($items) => $items->count() === 1)
            ->assertSee($transfer->transfer_number);

        $csvResponse = $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->get(route('inventory.transfers.reconciliation.export', ['status' => 'pending_dispatch']));
        $csvResponse->assertOk();
        $this->assertStringContainsString($transfer->transfer_number, $csvResponse->streamedContent());

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->getJson(route('inventory.transfers.reconciliation', ['status' => 'not-a-status']))
            ->assertUnprocessable();
    }


    public function test_reconciliation_is_company_scoped_and_date_filters_are_applied(): void
    {
        [$companyA, $branchA, $sourceA, $destinationA, $productA, $userA] = $this->fixture();
        [$companyB, $branchB, $sourceB, $destinationB, $productB, $userB] = $this->fixture();

        foreach ([[$companyA, $sourceA, $destinationA, $productA, $userA], [$companyB, $sourceB, $destinationB, $productB, $userB]] as [$company, $source, $destination, $product, $user]) {
            $this->actingAs($user)->withSession($this->sessionData($company, $user))
                ->post(route('inventory.movements.transfer'), [
                    'from_warehouse_id' => $source->id,
                    'to_warehouse_id' => $destination->id,
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_cost' => 2,
                ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $ownTransfer = DB::table('stock_transfers')->where('company_id', $companyA->id)->first();
        $foreignTransfer = DB::table('stock_transfers')->where('company_id', $companyB->id)->first();

        $page = $this->actingAs($userA)->withSession($this->sessionData($companyA, $userA))
            ->get(route('inventory.transfers.reconciliation'));
        $page->assertOk()
            ->assertViewHas('transfers', fn ($items) => $items->count() === 1)
            ->assertSee($ownTransfer->transfer_number)
            ->assertDontSee($foreignTransfer->transfer_number);

        $csv = $this->actingAs($userA)->withSession($this->sessionData($companyA, $userA))
            ->get(route('inventory.transfers.reconciliation.export'));
        $csv->assertOk();
        $csvContent = $csv->streamedContent();
        $this->assertStringContainsString($ownTransfer->transfer_number, $csvContent);
        $this->assertStringNotContainsString($foreignTransfer->transfer_number, $csvContent);

        $futureDate = now()->addDay()->toDateString();
        $this->actingAs($userA)->withSession($this->sessionData($companyA, $userA))
            ->get(route('inventory.transfers.reconciliation', ['from_date' => $futureDate]))
            ->assertOk()
            ->assertViewHas('transfers', fn ($items) => $items->isEmpty());
    }

    private function fixture(): array
    {
        $company=Company::create(['name'=>'Transfer Test Co','is_active'=>true]);
        $branch=Branch::create(['company_id'=>$company->id,'code'=>'LAE','name'=>'Lae','is_active'=>true]);
        $source=Warehouse::create(['company_id'=>$company->id,'branch_id'=>$branch->id,'code'=>'WH-SRC','name'=>'Source','is_active'=>true]);
        $destination=Warehouse::create(['company_id'=>$company->id,'branch_id'=>$branch->id,'code'=>'WH-DST','name'=>'Destination','is_active'=>true]);
        $product=Product::create(['company_id'=>$company->id,'sku'=>'TRF-'.uniqid(),'name'=>'Transfer SKU','unit'=>'each','standard_cost'=>2,'selling_price'=>4,'track_stock'=>true,'is_active'=>true]);
        $users=[];
        foreach(['Creator','Dispatcher','Receiver'] as $name){
            $user=User::create(['name'=>$name,'email'=>uniqid().'@example.test','password'=>'password']);
            $user->forceFill(['mfa_enabled_at'=>now(),'mfa_secret'=>'encrypted-test-secret'])->save();
            $user->companies()->attach($company->id,['role_code'=>'owner','is_active'=>true]);
            $users[]=$user;
        }
        return [$company,$branch,$source,$destination,$product,...$users];
    }

    private function sessionData(Company $company, User $user): array
    {
        return ['active_company_id'=>$company->id,'mfa_verified_user_id'=>$user->id];
    }
}
