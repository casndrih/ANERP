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

}
