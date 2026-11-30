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

final class WarehouseBinWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_putaway_allocates_only_existing_unallocated_warehouse_stock(): void
    {
        $company = Company::create(['name' => 'Bin Test Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-BIN', 'name' => 'Bin Warehouse', 'is_active' => true]);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'BIN-SKU', 'name' => 'Bin Product', 'unit' => 'each', 'standard_cost' => 2, 'selling_price' => 4, 'track_stock' => true, 'is_active' => true]);
        $user = User::create(['name' => 'Bin Manager', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        $session = ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];

        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 5, 2, $user->id, 'bin_test_opening');

        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.store'), [
            'warehouse_id' => $warehouse->id, 'code' => 'A-01-01', 'barcode' => 'BIN-A0101',
            'name' => 'Pick face A1', 'bin_type' => 'pick',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $binId = DB::table('warehouse_bins')->where('company_id', $company->id)->value('id');
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.putaway'), [
            'warehouse_bin_id' => $binId, 'product_id' => $product->id, 'quantity' => 3,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.putaway'), [
            'warehouse_bin_id' => $binId, 'product_id' => $product->id, 'quantity' => 3,
        ])->assertSessionHasErrors('quantity');

        $this->assertSame(5.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $balance = DB::table('stock_bin_movements')->where('warehouse_bin_id', $binId)->sum('quantity');
        $this->assertSame(3.0, (float) $balance);
        $this->assertDatabaseHas('warehouse_bins', ['id' => $binId, 'company_id' => $company->id, 'barcode' => 'BIN-A0101']);
    }

    public function test_bin_barcode_is_unique_within_a_company(): void
    {
        $company = Company::create(['name' => 'Bin Unique Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-1', 'name' => 'Warehouse 1']);
        $otherWarehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-2', 'name' => 'Warehouse 2']);
        $user = User::create(['name' => 'Bin Admin', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        $session = ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];

        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.store'), [
            'warehouse_id' => $warehouse->id, 'code' => 'A-01', 'barcode' => 'DUP-BIN',
            'bin_type' => 'pick',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.store'), [
            'warehouse_id' => $otherWarehouse->id, 'code' => 'B-01', 'barcode' => 'DUP-BIN',
            'bin_type' => 'pick',
        ])->assertSessionHasErrors('barcode');
    }

    public function test_inter_bin_transfer_moves_quantity_without_changing_warehouse_stock(): void
    {
        $company = Company::create(['name' => 'Bin Transfer Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-XFER', 'name' => 'Transfer Warehouse', 'is_active' => true]);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'XFER-SKU', 'name' => 'Transfer Product', 'unit' => 'each', 'standard_cost' => 5, 'selling_price' => 8, 'track_stock' => true, 'is_active' => true]);
        $user = User::create(['name' => 'Transfer Manager', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        $session = ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];

        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 8, 5, $user->id, 'bin_transfer_opening');
        foreach ([['SRC-01', 'SRC-BAR'], ['DST-01', 'DST-BAR']] as [$code, $barcode]) {
            $this->actingAs($user)->withSession($session)->post(route('inventory.bins.store'), [
                'warehouse_id' => $warehouse->id, 'code' => $code, 'barcode' => $barcode, 'bin_type' => 'pick',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $source = DB::table('warehouse_bins')->where('barcode', 'SRC-BAR')->first();
        $destination = DB::table('warehouse_bins')->where('barcode', 'DST-BAR')->first();
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.putaway'), [
            'warehouse_bin_id' => $source->id, 'product_id' => $product->id, 'quantity' => 5,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.transfer'), [
            'source_bin_id' => $source->id, 'destination_bin_id' => $destination->id,
            'product_id' => $product->id, 'quantity' => 3,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $balance = fn ($binId) => (float) DB::table('stock_bin_movements')->where('warehouse_bin_id', $binId)->where('product_id', $product->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('pick','transfer_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
        $this->assertSame(2.0, $balance($source->id));
        $this->assertSame(3.0, $balance($destination->id));
        $this->assertSame(8.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));

        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.transfer'), [
            'source_bin_id' => $source->id, 'destination_bin_id' => $destination->id,
            'product_id' => $product->id, 'quantity' => 3,
        ])->assertSessionHasErrors('quantity');
    }


    public function test_quarantine_requires_independent_disposition_and_posts_only_real_disposal(): void
    {
        $company = Company::create(['name' => 'Quarantine Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-Q', 'name' => 'Quarantine Warehouse', 'is_active' => true]);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'Q-SKU', 'name' => 'Quarantine Product', 'unit' => 'each', 'standard_cost' => 5, 'selling_price' => 8, 'track_stock' => true, 'is_active' => true]);
        $manager = User::create(['name' => 'Quarantine Manager', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $approver = User::create(['name' => 'Quarantine Approver', 'email' => uniqid().'@example.test', 'password' => 'password']);
        foreach ([$manager, $approver] as $user) {
            $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
            $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        }
        $session = fn ($user) => ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 8, 5, $manager->id, 'quarantine_opening');
        foreach ([['PICK-Q', 'PICK-Q-BAR', 'pick'], ['HOLD-Q', 'HOLD-Q-BAR', 'quarantine'], ['PICK-R', 'PICK-R-BAR', 'reserve']] as [$code, $barcode, $type]) {
            $this->actingAs($manager)->withSession($session($manager))->post(route('inventory.bins.store'), [
                'warehouse_id' => $warehouse->id, 'code' => $code, 'barcode' => $barcode, 'bin_type' => $type,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $source = DB::table('warehouse_bins')->where('barcode', 'PICK-Q-BAR')->first();
        $hold = DB::table('warehouse_bins')->where('barcode', 'HOLD-Q-BAR')->first();
        $releaseBin = DB::table('warehouse_bins')->where('barcode', 'PICK-R-BAR')->first();
        $this->actingAs($manager)->withSession($session($manager))->post(route('inventory.bins.putaway'), [
            'warehouse_bin_id' => $source->id, 'product_id' => $product->id, 'quantity' => 5,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($manager)->withSession($session($manager))->post(route('inventory.bins.quarantine'), [
            'source_bin_id' => $source->id, 'quarantine_bin_id' => $hold->id, 'product_id' => $product->id,
            'quantity' => 2, 'reason' => 'Damaged packaging pending inspection',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $case = DB::table('stock_quarantine_cases')->first();
        $this->assertSame(8.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $this->actingAs($manager)->withSession($session($manager))->post(route('inventory.bins.quarantine.release', $case->id), [
            'destination_bin_id' => $releaseBin->id, 'resolution_notes' => 'Creator cannot approve own case',
        ])->assertForbidden();
        $this->actingAs($approver)->withSession($session($approver))->post(route('inventory.bins.quarantine.release', $case->id), [
            'destination_bin_id' => $releaseBin->id, 'resolution_notes' => 'Inspection passed',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_quarantine_cases', ['id' => $case->id, 'status' => 'released']);
        $this->assertSame(8.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $this->actingAs($manager)->withSession($session($manager))->post(route('inventory.bins.quarantine'), [
            'source_bin_id' => $source->id, 'quarantine_bin_id' => $hold->id, 'product_id' => $product->id,
            'quantity' => 1, 'reason' => 'Contamination confirmed',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $disposeCase = DB::table('stock_quarantine_cases')->where('status', 'open')->first();
        $this->actingAs($approver)->withSession($session($approver))->post(route('inventory.bins.quarantine.dispose', $disposeCase->id), [
            'resolution_notes' => 'Disposed under approved waste procedure',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_quarantine_cases', ['id' => $disposeCase->id, 'status' => 'disposed']);
        $this->assertSame(7.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $this->assertDatabaseHas('stock_bin_movements', ['reference_id' => $disposeCase->id, 'movement_type' => 'quarantine_dispose', 'quantity' => 1]);
    }

    public function test_cycle_count_variance_requires_independent_approval_and_posts_once(): void
    {
        $company = Company::create(['name' => 'Cycle Count Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-CC', 'name' => 'Cycle Count Warehouse', 'is_active' => true]);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'CC-SKU', 'name' => 'Cycle Count Product', 'unit' => 'each', 'standard_cost' => 5, 'selling_price' => 8, 'track_stock' => true, 'is_active' => true]);
        $counter = User::create(['name' => 'Counter', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $approver = User::create(['name' => 'Count Approver', 'email' => uniqid().'@example.test', 'password' => 'password']);
        foreach ([$counter, $approver] as $user) { $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save(); $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]); }
        $session = fn ($user) => ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 10, 5, $counter->id, 'cycle_count_opening');
        $this->actingAs($counter)->withSession($session($counter))->post(route('inventory.bins.store'), ['warehouse_id' => $warehouse->id, 'code' => 'CC-01', 'barcode' => 'CC-01-BAR', 'bin_type' => 'pick'])->assertRedirect()->assertSessionHasNoErrors();
        $bin = DB::table('warehouse_bins')->where('barcode', 'CC-01-BAR')->first();
        $this->actingAs($counter)->withSession($session($counter))->post(route('inventory.bins.putaway'), ['warehouse_bin_id' => $bin->id, 'product_id' => $product->id, 'quantity' => 6])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($counter)->withSession($session($counter))->post(route('inventory.bins.cycle-counts.store'), ['warehouse_bin_id' => $bin->id, 'product_id' => $product->id, 'counted_quantity' => 4, 'reason' => 'Monthly stocktake sheet 001'])->assertRedirect()->assertSessionHasNoErrors();
        $count = DB::table('stock_bin_cycle_counts')->first();
        $this->assertSame(10.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $this->actingAs($counter)->withSession($session($counter))->post(route('inventory.bins.cycle-counts.approve', $count->id), ['approval_notes' => 'Self approval'])->assertForbidden();
        $this->actingAs($approver)->withSession($session($approver))->post(route('inventory.bins.cycle-counts.approve', $count->id), ['approval_notes' => 'Verified against signed count sheet'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(8.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $this->assertDatabaseHas('stock_bin_cycle_counts', ['id' => $count->id, 'status' => 'approved', 'variance' => -2]);
        $this->assertDatabaseHas('stock_bin_movements', ['reference_type' => 'bin_cycle_count', 'reference_id' => $count->id, 'movement_type' => 'cycle_count_out', 'quantity' => 2]);
        $this->actingAs($approver)->withSession($session($approver))->post(route('inventory.bins.cycle-counts.approve', $count->id), ['approval_notes' => 'Duplicate'])->assertStatus(409);
        $this->assertSame(8.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
    }


    public function test_pick_bin_replenishment_moves_only_available_reserve_stock(): void
    {
        $company = Company::create(['name' => 'Replenishment Co', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-REP', 'name' => 'Replenishment Warehouse', 'is_active' => true]);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'REP-SKU', 'name' => 'Replenishment Product', 'unit' => 'each', 'standard_cost' => 3, 'selling_price' => 6, 'track_stock' => true, 'is_active' => true]);
        $user = User::create(['name' => 'Replenishment Manager', 'email' => uniqid().'@example.test', 'password' => 'password']);
        $user->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'encrypted-test-secret'])->save();
        $user->companies()->attach($company->id, ['role_code' => 'owner', 'is_active' => true]);
        $session = ['active_company_id' => $company->id, 'mfa_verified_user_id' => $user->id];
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 20, 3, $user->id, 'bin_replenishment_opening');
        foreach ([['PICK-REP','PICK-REP-BAR','pick'],['RES-REP','RES-REP-BAR','reserve']] as [$code,$barcode,$type]) {
            $this->actingAs($user)->withSession($session)->post(route('inventory.bins.store'), [
                'warehouse_id'=>$warehouse->id,'code'=>$code,'barcode'=>$barcode,'bin_type'=>$type,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $pick = DB::table('warehouse_bins')->where('barcode','PICK-REP-BAR')->first();
        $reserve = DB::table('warehouse_bins')->where('barcode','RES-REP-BAR')->first();
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.putaway'), [
            'warehouse_bin_id'=>$pick->id,'product_id'=>$product->id,'quantity'=>2,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.putaway'), [
            'warehouse_bin_id'=>$reserve->id,'product_id'=>$product->id,'quantity'=>8,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.replenishment-rules.store'), [
            'pick_bin_id'=>$pick->id,'reserve_bin_id'=>$reserve->id,'product_id'=>$product->id,
            'minimum_quantity'=>3,'maximum_quantity'=>7,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $rule = DB::table('bin_replenishment_rules')->first();
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.replenishment-rules.run',$rule->id))
            ->assertRedirect()->assertSessionHasNoErrors();
        $balance = fn ($id) => (float) DB::table('stock_bin_movements')->where('warehouse_bin_id',$id)->where('product_id',$product->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('transfer_out','pick') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
        $this->assertSame(7.0, $balance($pick->id));
        $this->assertSame(3.0, $balance($reserve->id));
        $this->assertSame(20.0, InventoryLedger::onHand($company->id,$warehouse->id,$product->id));
        $this->actingAs($user)->withSession($session)->post(route('inventory.bins.replenishment-rules.run',$rule->id))
            ->assertSessionHasErrors('rule');
    }

}
