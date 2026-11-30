<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SalesOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_order_reserves_stock_fulfils_to_invoice_and_posts_cost_of_sales(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster] = $this->fixture();
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 10, 3, $creator->id, 'test_opening');

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('sales.orders.store'), [
                'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
                'order_number' => 'SO-001', 'order_date' => '2026-11-28',
                'gst_treatment' => 'standard', 'lines' => [
                    ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100],
                ],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $order = SalesOrder::where('order_number', 'SO-001')->firstOrFail();
        self::assertSame(200.0, (float) $order->net_amount);
        self::assertSame(20.0, (float) $order->gst_amount);
        self::assertSame(220.0, (float) $order->total_amount);

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('sales.orders.approve', $order->id))->assertForbidden();
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('sales.orders.approve', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'approved']);

        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('sales.orders.fulfill', $order->id))->assertForbidden();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.orders.fulfill', $order->id))->assertRedirect()->assertSessionHasNoErrors();

        $order->refresh();
        $lineForDispatch = $order->lines()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-SO-001',
                'lines' => [['sales_order_line_id' => $lineForDispatch->id, 'quantity' => 2]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatchForOrder = \App\Models\SalesDispatch::where('dispatch_number', 'DN-SO-001')->firstOrFail();
        DB::table('product_barcodes')->insert([
            'company_id' => $company->id, 'product_id' => $product->id, 'barcode' => 'CASE-PICK-001',
            'barcode_type' => 'alias', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $dispatchForOrder->id), [
                'scan_code' => 'CASE-PICK-001', 'quantity' => 2,
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.dispatch', $dispatchForOrder->id))
            ->assertRedirect()->assertSessionHasNoErrors();

        $order->refresh();
        self::assertSame('fulfilled', $order->status);
        self::assertNotNull($order->customer_invoice_id);
        $invoice = DB::table('customer_invoices')->where('id', $order->customer_invoice_id)->first();
        self::assertSame('draft', $invoice->status);
        self::assertSame(220.0, (float) $invoice->amount);
        self::assertSame(1, DB::table('customer_invoice_lines')->where('customer_invoice_id', $invoice->id)->count());
        self::assertSame(8.0, \App\Support\InventoryLedger::onHand($company->id, $warehouse->id, $product->id));

        $this->actingAs($poster)->withSession($this->sessionData($company, $poster))
            ->post(route('finance.invoices.post', $invoice->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_invoices', ['id' => $invoice->id, 'status' => 'posted']);
        $this->assertDatabaseHas('journal_lines', [
            'account_id' => Account::where('company_id', $company->id)->where('account_code', '2100')->value('id'),
            'debit' => 0, 'credit' => 20,
        ]);
        $this->assertDatabaseHas('journal_lines', [
            'account_id' => Account::where('company_id', $company->id)->where('account_code', '5000')->value('id'),
            'debit' => 6, 'credit' => 0,
        ]);
    }

    public function test_approved_orders_reserve_stock_against_overbooking(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster] = $this->fixture();
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 10, 3, $creator->id, 'test_opening');

        foreach ([['SO-RES-1', 7], ['SO-RES-2', 4]] as [$number, $quantity]) {
            $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
                ->post(route('sales.orders.store'), [
                    'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
                    'order_number' => $number, 'order_date' => '2026-11-28',
                    'gst_treatment' => 'out_of_scope', 'lines' => [
                        ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 10],
                    ],
                ])->assertRedirect()->assertSessionHasNoErrors();
            $order = SalesOrder::where('order_number', $number)->firstOrFail();
            $response = $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
                ->post(route('sales.orders.approve', $order->id));
            if ($number === 'SO-RES-1') {
                $response->assertRedirect()->assertSessionHasNoErrors();
            } else {
                $response->assertSessionHasErrors('stock');
            }
        }
        $this->assertDatabaseHas('sales_orders', ['order_number' => 'SO-RES-1', 'status' => 'approved']);
        $this->assertDatabaseHas('sales_orders', ['order_number' => 'SO-RES-2', 'status' => 'draft']);
    }

    public function test_fulfilled_order_supports_partial_dispatches_and_proof_of_delivery_without_over_dispatch(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster] = $this->fixture();
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 5, 3, $creator->id, 'dispatch_opening');

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('sales.orders.store'), [
                'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
                'order_number' => 'SO-DISPATCH-1', 'order_date' => '2026-11-29',
                'gst_treatment' => 'out_of_scope', 'lines' => [
                    ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 10],
                ],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $order = SalesOrder::where('order_number', 'SO-DISPATCH-1')->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('sales.orders.approve', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.orders.fulfill', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $line = $order->lines()->firstOrFail();

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-001', 'carrier_name' => 'Local Transport',
                'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 1.25]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = \App\Models\SalesDispatch::where('dispatch_number', 'DN-001')->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.dispatch', $dispatch->id))->assertSessionHasErrors('picking');
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $dispatch->id), [
                'scan_code' => $product->sku, 'quantity' => 1.25,
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $dispatch->id), [
                'scan_code' => $product->sku, 'quantity' => 0.01,
            ])->assertSessionHasErrors('scan_code');
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.dispatch', $dispatch->id))->assertRedirect()->assertSessionHasNoErrors();
        $invoiceId = $order->refresh()->customer_invoice_id;
        $this->actingAs($poster)->withSession($this->sessionData($company, $poster))
            ->post(route('finance.invoices.post', $invoiceId))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_invoices', ['id' => $invoiceId, 'status' => 'posted', 'amount' => '12.50']);
        $this->assertDatabaseHas('customer_invoice_lines', [
            'customer_invoice_id' => $invoiceId, 'sales_order_line_id' => $line->id,
            'quantity' => '1.250', 'net_amount' => '12.50',
        ]);
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.pod', $dispatch->id), [
                'received_by' => 'Site Receiver', 'pod_reference' => 'SIGNED-DN-001',
                'pod_notes' => 'All cartons received in good condition.',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_dispatches', [
            'id' => $dispatch->id, 'status' => 'delivered',
            'received_by' => 'Site Receiver', 'pod_reference' => 'SIGNED-DN-001',
        ]);

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-002',
                'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 0.75]],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-003',
                'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 0.01]],
            ])->assertSessionHasErrors('lines');

        self::assertSame(2, \App\Models\SalesDispatch::where('sales_order_id', $order->id)->count());
    }

    public function test_later_partial_delivery_creates_a_dispatch_linked_debit_note_after_invoice_posting(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster] = $this->fixture();
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 10, 3, $creator->id, 'partial_invoice_opening');

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('sales.orders.store'), [
                'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
                'order_number' => 'SO-PARTIAL-BILL-001', 'order_date' => '2026-12-01',
                'gst_treatment' => 'out_of_scope',
                'lines' => [['product_id' => $product->id, 'quantity' => 10, 'unit_price' => 10]],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $order = SalesOrder::where('order_number', 'SO-PARTIAL-BILL-001')->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('sales.orders.approve', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.orders.fulfill', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $line = $order->lines()->firstOrFail();

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-PARTIAL-001',
                'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 4]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $first = \App\Models\SalesDispatch::where('dispatch_number', 'DN-PARTIAL-001')->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $first->id), ['scan_code' => $product->sku, 'quantity' => 4])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.dispatch', $first->id))->assertRedirect()->assertSessionHasNoErrors();

        $invoiceId = $order->refresh()->customer_invoice_id;
        $this->assertDatabaseHas('customer_invoice_lines', [
            'customer_invoice_id' => $invoiceId, 'sales_order_line_id' => $line->id,
            'quantity' => '4.000', 'net_amount' => '40.00', 'total_amount' => '40.00',
        ]);
        $this->assertDatabaseHas('customer_invoices', ['id' => $invoiceId, 'status' => 'draft', 'amount' => '40.00']);

        $this->actingAs($poster)->withSession($this->sessionData($company, $poster))
            ->post(route('finance.invoices.post', $invoiceId))->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-PARTIAL-002',
                'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 6]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $second = \App\Models\SalesDispatch::where('dispatch_number', 'DN-PARTIAL-002')->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $second->id), ['scan_code' => $product->sku, 'quantity' => 6])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.dispatch', $second->id))->assertRedirect()->assertSessionHasNoErrors();

        $debitNote = DB::table('customer_debit_notes')->where('sales_dispatch_id', $second->id)->first();
        self::assertNotNull($debitNote);
        self::assertSame(60.0, (float) $debitNote->amount);
        self::assertSame(60.0, (float) $debitNote->net_amount);
        self::assertSame(0.0, (float) $debitNote->gst_amount);
        self::assertSame('draft', $debitNote->status);
        $this->assertDatabaseHas('customer_invoices', ['id' => $invoiceId, 'status' => 'posted', 'amount' => '40.00']);

        $this->actingAs($poster)->withSession($this->sessionData($company, $poster))
            ->post(route('finance.debit-notes.post', $debitNote->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_debit_notes', ['id' => $debitNote->id, 'status' => 'posted']);
        $this->assertDatabaseHas('journal_lines', [
            'account_id' => DB::table('customer_invoices')->where('id', $invoiceId)->value('revenue_account_id'),
            'debit' => '0.00', 'credit' => '60.00',
        ]);
    }

    public function test_configured_warehouse_bins_require_a_matching_bin_barcode_and_available_bin_stock(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster] = $this->fixture();
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 4, 3, $creator->id, 'bin_pick_opening');

        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('sales.orders.store'), [
                'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
                'order_number' => 'SO-BIN-001', 'order_date' => '2026-11-29',
                'gst_treatment' => 'out_of_scope', 'lines' => [
                    ['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 10],
                ],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $order = SalesOrder::where('order_number', 'SO-BIN-001')->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company, $approver))
            ->post(route('sales.orders.approve', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.orders.fulfill', $order->id))->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('inventory.bins.store'), [
                'warehouse_id' => $warehouse->id, 'code' => 'PICK-A1', 'barcode' => 'BIN-PICK-A1', 'bin_type' => 'pick',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $binId = DB::table('warehouse_bins')->where('company_id', $company->id)->value('id');
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('inventory.bins.putaway'), [
                'warehouse_bin_id' => $binId, 'product_id' => $product->id, 'quantity' => 3,
            ])->assertRedirect()->assertSessionHasNoErrors();

        $line = $order->lines()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.store', $order->id), [
                'dispatch_number' => 'DN-BIN-001', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 2]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = \App\Models\SalesDispatch::where('dispatch_number', 'DN-BIN-001')->firstOrFail();

        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $dispatch->id), ['scan_code' => $product->sku, 'quantity' => 1])
            ->assertSessionHasErrors('bin_barcode');
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $dispatch->id), [
                'scan_code' => $product->sku, 'bin_barcode' => 'UNKNOWN-BIN', 'quantity' => 1,
            ])->assertSessionHasErrors('bin_barcode');
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.scan', $dispatch->id), [
                'scan_code' => $product->sku, 'bin_barcode' => 'BIN-PICK-A1', 'quantity' => 2,
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales_dispatch_pick_scans', [
            'sales_dispatch_id' => $dispatch->id, 'warehouse_bin_id' => $binId, 'scan_code' => $product->sku,
        ]);
        $this->assertDatabaseHas('stock_bin_movements', [
            'warehouse_bin_id' => $binId, 'product_id' => $product->id, 'movement_type' => 'pick', 'quantity' => 2,
        ]);
        $this->actingAs($fulfiller)->withSession($this->sessionData($company, $fulfiller))
            ->post(route('sales.dispatches.dispatch', $dispatch->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_bin_movements', [
            'warehouse_bin_id' => $binId, 'product_id' => $product->id, 'movement_type' => 'dispatch_complete', 'quantity' => 2,
        ]);
        $this->assertSame(2.0, InventoryLedger::onHand($company->id, $warehouse->id, $product->id));
        $binOnHand = (float) DB::table('stock_bin_movements')->where('warehouse_bin_id', $binId)->where('product_id', $product->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','transfer_in') THEN quantity WHEN movement_type IN ('pick','transfer_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance');
        $this->assertSame(1.0, $binOnHand);
    }

    public function test_customer_price_list_and_discount_ceiling_are_enforced_server_side(): void
    {
        [$company,$branch,$warehouse,$customer,$product,$creator]=$this->fixture();
        $list=DB::table('customer_price_lists')->insertGetId(['company_id'=>$company->id,'code'=>'WHOLESALE','name'=>'Wholesale','currency'=>'PGK','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('customer_price_list_items')->insert(['company_id'=>$company->id,'price_list_id'=>$list,'product_id'=>$product->id,'unit_price'=>80,'created_at'=>now(),'updated_at'=>now()]);
        $customer->update(['price_list_id'=>$list,'max_discount_percent'=>5]);
        $creator->companies()->updateExistingPivot($company->id,['role_code'=>'sales_cashier']);
        $payload=['warehouse_id'=>$warehouse->id,'customer_id'=>$customer->id,'order_number'=>'SO-PRICE-001','order_date'=>now()->toDateString(),'gst_treatment'=>'out_of_scope','lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price'=>80,'discount_percent'=>5]]];
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('sales.orders.store'),$payload)->assertRedirect()->assertSessionHasNoErrors();
        $line=DB::table('sales_order_lines')->join('sales_orders','sales_orders.id','=','sales_order_lines.sales_order_id')->where('sales_orders.order_number','SO-PRICE-001')->first();
        $this->assertSame(80.0,(float)$line->list_price);$this->assertSame(5.0,(float)$line->discount_percent);$this->assertSame(76.0,(float)$line->unit_price);$this->assertSame(152.0,(float)$line->net_amount);
        $payload['order_number']='SO-PRICE-002';$payload['lines'][0]['discount_percent']=5.01;
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('sales.orders.store'),$payload)->assertSessionHasErrors('lines');
        $payload['order_number']='SO-PRICE-003';$payload['lines'][0]['discount_percent']=0;$payload['lines'][0]['unit_price']=90;
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('sales.orders.store'),$payload)->assertForbidden();
    }

    public function test_pod_signature_and_delivery_documents_are_stored_privately_and_downloaded_through_scoped_route(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster] = $this->fixture();
        \Illuminate\Support\Facades\Storage::fake('local');
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 3, 3, $creator->id, 'pod_evidence_opening');
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))
            ->post(route('sales.orders.store'), ['warehouse_id'=>$warehouse->id,'customer_id'=>$customer->id,'order_number'=>'SO-POD-EVIDENCE','order_date'=>'2026-11-30','gst_treatment'=>'out_of_scope','lines'=>[['product_id'=>$product->id,'quantity'=>1,'unit_price'=>10]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $order = SalesOrder::where('order_number','SO-POD-EVIDENCE')->firstOrFail();
        $this->actingAs($approver)->withSession($this->sessionData($company,$approver))->post(route('sales.orders.approve',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))->post(route('sales.orders.fulfill',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $line = $order->lines()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))->post(route('sales.dispatches.store',$order->id),['dispatch_number'=>'DN-POD-EVIDENCE','lines'=>[['sales_order_line_id'=>$line->id,'quantity'=>1]]])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = \App\Models\SalesDispatch::where('dispatch_number','DN-POD-EVIDENCE')->firstOrFail();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))->post(route('sales.dispatches.scan',$dispatch->id),['scan_code'=>$product->sku,'quantity'=>1])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))->post(route('sales.dispatches.dispatch',$dispatch->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))->post(route('sales.dispatches.pod',$dispatch->id),[
            'received_by'=>'Signed Receiver','pod_reference'=>'POD-IMAGE-001',
            'signature_image'=>\Illuminate\Http\UploadedFile::fake()->image('receiver-signature.png'),
            'pod_files'=>[\Illuminate\Http\UploadedFile::fake()->create('signed-docket.pdf',100,'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $evidence = DB::table('sales_dispatch_pod_attachments')->where('sales_dispatch_id',$dispatch->id)->orderBy('id')->get();
        $this->assertCount(2,$evidence);
        $this->assertSame(['signature','document'],$evidence->pluck('evidence_type')->all());
        foreach($evidence as $item) \Illuminate\Support\Facades\Storage::disk('local')->assertExists($item->storage_path);
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))
            ->get(route('sales.dispatches.pod-evidence',[$dispatch->id,$evidence[0]->id]))
            ->assertOk()->assertHeader('content-type','image/png');
        $this->actingAs($fulfiller)->withSession($this->sessionData($company,$fulfiller))
            ->get(route('sales.dispatches.pod-evidence',[$dispatch->id,999999]))->assertNotFound();
    }

    public function test_product_barcode_aliases_are_company_unique_and_gtin_check_digits_are_validated(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator] = array_slice($this->fixture(), 0, 6);
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))->post(route('inventory.products.store'), [
            'sku'=>'SKU-BARCODE-NEW','name'=>'Barcode Test Item','barcode'=>'4006381333931',
            'barcode_aliases'=>"CASE-001\n4006381333931",'unit'=>'each','standard_cost'=>2,'selling_price'=>4,'track_stock'=>1,
        ])->assertSessionHasErrors('barcode_aliases');
        $this->actingAs($creator)->withSession($this->sessionData($company, $creator))->post(route('inventory.products.store'), [
            'sku'=>'SKU-BARCODE-NEW','name'=>'Barcode Test Item','barcode'=>'4006381333931',
            'barcode_aliases'=>"CASE-001\nCASE-002",'unit'=>'each','standard_cost'=>2,'selling_price'=>4,'track_stock'=>1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $created=Product::where('company_id',$company->id)->where('sku','SKU-BARCODE-NEW')->firstOrFail();
        $this->assertDatabaseHas('product_barcodes',['company_id'=>$company->id,'product_id'=>$created->id,'barcode'=>'4006381333931','barcode_type'=>'primary']);
        $this->assertDatabaseHas('product_barcodes',['company_id'=>$company->id,'product_id'=>$created->id,'barcode'=>'CASE-001','barcode_type'=>'alias']);
        $this->assertDatabaseHas('product_barcodes',['company_id'=>$company->id,'product_id'=>$created->id,'barcode'=>'CASE-002','barcode_type'=>'alias']);
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('inventory.products.store'), [
            'sku'=>'SKU-BARCODE-DUP','name'=>'Duplicate Barcode Item','barcode_aliases'=>'CASE-001','unit'=>'each','standard_cost'=>2,'selling_price'=>4,
        ])->assertSessionHasErrors('barcode_aliases');
        $this->actingAs($creator)->withSession($this->sessionData($company,$creator))->post(route('inventory.products.store'), [
            'sku'=>'SKU-BARCODE-BAD-GTIN','name'=>'Invalid GTIN','barcode'=>'4006381333932','unit'=>'each','standard_cost'=>2,'selling_price'=>4,
        ])->assertSessionHasErrors('barcode_aliases');
    }

    public function test_delivery_run_records_failed_stops_and_retries_them_with_existing_pod_workflow(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller] = array_slice($this->fixture(), 0, 8);
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 3, 3, $creator->id, 'delivery_run_opening');
        $session = fn ($user) => $this->sessionData($company, $user);

        $this->actingAs($creator)->withSession($session($creator))->post(route('sales.orders.store'), [
            'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
            'order_number' => 'SO-DELIVERY-RUN-001', 'order_date' => now()->toDateString(),
            'gst_treatment' => 'out_of_scope', 'lines' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 10]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $order = SalesOrder::where('order_number', 'SO-DELIVERY-RUN-001')->firstOrFail();
        $this->actingAs($approver)->withSession($session($approver))->post(route('sales.orders.approve', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.orders.fulfill', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $line = $order->lines()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.dispatches.store', $order->id), [
            'dispatch_number' => 'DN-DELIVERY-RUN-001', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = \\App\\Models\\SalesDispatch::where('dispatch_number', 'DN-DELIVERY-RUN-001')->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.dispatches.scan', $dispatch->id), [
            'scan_code' => $product->sku, 'quantity' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.dispatches.dispatch', $dispatch->id))->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.store'), [
            'run_number' => 'RUN-DELIVERY-001', 'driver_name' => 'Test Driver', 'vehicle_reference' => 'LAE-001',
            'scheduled_at' => now()->addHour()->toDateTimeString(), 'dispatch_ids' => [$dispatch->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $run = \\App\\Models\\SalesDeliveryRun::where('run_number', 'RUN-DELIVERY-001')->firstOrFail();
        $stop = $run->stops()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.start', $run->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.stops.arrive', [$run->id, $stop->id]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_delivery_run_stops', ['id' => $stop->id, 'status' => 'arrived']);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.stops.fail', [$run->id, $stop->id]), [
            'failure_reason' => 'Customer premises closed',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_delivery_run_stops', ['id' => $stop->id, 'status' => 'failed', 'failure_reason' => 'Customer premises closed']);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.complete', $run->id))->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.store'), [
            'run_number' => 'RUN-DELIVERY-002', 'driver_name' => 'Test Driver', 'vehicle_reference' => 'LAE-001',
            'scheduled_at' => now()->addHours(2)->toDateTimeString(), 'dispatch_ids' => [$dispatch->id],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $retry = \\App\\Models\\SalesDeliveryRun::where('run_number', 'RUN-DELIVERY-002')->firstOrFail();
        $retryStop = $retry->stops()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.start', $retry->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.stops.arrive', [$retry->id, $retryStop->id]))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.dispatches.pod', $dispatch->id), [
            'received_by' => 'Customer Receiver', 'pod_reference' => 'POD-DELIVERY-002',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_delivery_run_stops', [
            'id' => $retryStop->id, 'status' => 'delivered', 'delivery_outcome' => 'delivered',
            'pod_reference' => null,
        ]);
        $this->assertDatabaseHas('sales_dispatches', ['id' => $dispatch->id, 'status' => 'delivered', 'pod_reference' => 'POD-DELIVERY-002']);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))->post(route('sales.delivery-runs.complete', $retry->id))->assertRedirect()->assertSessionHasNoErrors();
    }

    private function fixture(): array
    {
        $company = Company::create(['name' => 'Sales Workflow Co', 'is_active' => true, 'gst_registered' => true, 'gst_registration_number' => 'GST-CO-100']);
        $branch = Branch::create(['company_id' => $company->id, 'code' => 'LAE', 'name' => 'Lae', 'is_active' => true]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'WH-SALES', 'name' => 'Sales Warehouse', 'is_active' => true]);
        $customer = Customer::create(['company_id' => $company->id, 'code' => 'CUST-SALES', 'name' => 'Sales Customer', 'is_active' => true]);
        $product = Product::create([
            'company_id' => $company->id, 'sku' => 'SKU-SALES', 'name' => 'Test Product',
            'unit' => 'each', 'standard_cost' => 3, 'selling_price' => 100, 'track_stock' => true, 'is_active' => true, 'barcode' => '4006381333931',
        ]);
        $creator = $this->owner($company, 'sales-creator');
        $approver = $this->owner($company, 'sales-approver');
        $fulfiller = $this->owner($company, 'sales-fulfiller');
        $poster = $this->owner($company, 'sales-poster');
        return [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller, $poster];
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

    public function test_sales_order_approval_reserves_specific_bins_and_picking_cannot_use_an_unallocated_bin(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller] = array_slice($this->fixture(), 0, 8);
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 8, 3, $creator->id, 'bin_allocation_opening');
        $session = fn ($user) => $this->sessionData($company, $user);

        foreach ([['PICK-ALLOC','BIN-PICK-ALLOC','pick',2],['RES-ALLOC','BIN-RES-ALLOC','reserve',2],['RES-FREE','BIN-RES-FREE','reserve',1]] as [$code,$barcode,$type,$qty]) {
            $this->actingAs($fulfiller)->withSession($session($fulfiller))
                ->post(route('inventory.bins.store'), [
                    'warehouse_id'=>$warehouse->id,'code'=>$code,'barcode'=>$barcode,'bin_type'=>$type,
                ])->assertRedirect()->assertSessionHasNoErrors();
            $bin = DB::table('warehouse_bins')->where('company_id',$company->id)->where('barcode',$barcode)->first();
            $this->actingAs($fulfiller)->withSession($session($fulfiller))
                ->post(route('inventory.bins.putaway'), [
                    'warehouse_bin_id'=>$bin->id,'product_id'=>$product->id,'quantity'=>$qty,
                ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $pick = DB::table('warehouse_bins')->where('barcode','BIN-PICK-ALLOC')->first();
        $freeReserve = DB::table('warehouse_bins')->where('barcode','BIN-RES-FREE')->first();

        foreach ([['SO-ALLOC-1',4],['SO-ALLOC-2',2]] as [$number,$qty]) {
            $this->actingAs($creator)->withSession($session($creator))
                ->post(route('sales.orders.store'), [
                    'warehouse_id'=>$warehouse->id,'customer_id'=>$customer->id,'order_number'=>$number,
                    'order_date'=>'2026-11-30','gst_treatment'=>'out_of_scope',
                    'lines'=>[['product_id'=>$product->id,'quantity'=>$qty,'unit_price'=>10]],
                ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $order = SalesOrder::where('order_number','SO-ALLOC-1')->firstOrFail();
        $second = SalesOrder::where('order_number','SO-ALLOC-2')->firstOrFail();
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.orders.approve',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $allocations = DB::table('sales_order_bin_allocations')->where('sales_order_id',$order->id)->get();
        $this->assertSame(4.0, (float) $allocations->sum('reserved_quantity'));
        $this->assertSame(2.0, (float) $allocations->firstWhere('warehouse_bin_id',$pick->id)->reserved_quantity);
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.orders.approve',$second->id))->assertSessionHasErrors('stock');

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.orders.fulfill',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $order->refresh();
        $line = $order->lines()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.store',$order->id), [
                'dispatch_number'=>'DN-ALLOC-1','lines'=>[['sales_order_line_id'=>$line->id,'quantity'=>1]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = \App\Models\SalesDispatch::where('dispatch_number','DN-ALLOC-1')->firstOrFail();

        $pickListResponse = $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->get(route('sales.dispatches.pick-list.export',$dispatch->id))->assertOk();
        $pickList = $pickListResponse->streamedContent();
        $this->assertStringContainsString('BIN-PICK-ALLOC', $pickList);
        $this->assertStringContainsString('BIN-RES-ALLOC', $pickList);
        $this->assertStringContainsString('Suggested pick quantity', $pickList);
        $this->assertStringContainsString('1.000', $pickList);

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.scan',$dispatch->id), [
                'scan_code'=>$product->sku,'bin_barcode'=>$freeReserve->barcode,'quantity'=>1,
            ])->assertSessionHasErrors('bin_barcode');
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.scan',$dispatch->id), [
                'scan_code'=>$product->sku,'bin_barcode'=>$pick->barcode,'quantity'=>1,
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.transfer'), [
                'source_bin_id'=>$pick->id,'destination_bin_id'=>$freeReserve->id,
                'product_id'=>$product->id,'quantity'=>0.5,
            ])->assertSessionHasErrors('quantity');
        $allocation = DB::table('sales_order_bin_allocations')->where('sales_order_id',$order->id)
            ->where('warehouse_bin_id',$pick->id)->first();
        $this->assertSame(1.0, (float) $allocation->reserved_quantity - (float) $allocation->picked_quantity);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->get(route('sales.orders.index'))->assertOk()->assertSee('Warehouse bin allocations')
            ->assertSee('BIN-PICK-ALLOC')->assertSee('Reserved 2.000')->assertSee('Picked 1.000');
    }

    public function test_cancelling_approved_sales_order_releases_bin_allocations(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller] = array_slice($this->fixture(), 0, 8);
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 5, 3, $creator->id, 'bin_cancel_opening');
        $session = fn ($user) => $this->sessionData($company, $user);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.store'), ['warehouse_id'=>$warehouse->id,'code'=>'PICK-CANCEL','barcode'=>'BIN-CANCEL','bin_type'=>'pick'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $bin = DB::table('warehouse_bins')->where('barcode','BIN-CANCEL')->first();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.putaway'), ['warehouse_bin_id'=>$bin->id,'product_id'=>$product->id,'quantity'=>3])
            ->assertRedirect()->assertSessionHasNoErrors();
        foreach (['SO-CANCEL-1','SO-CANCEL-2'] as $number) {
            $this->actingAs($creator)->withSession($session($creator))
                ->post(route('sales.orders.store'), [
                    'warehouse_id'=>$warehouse->id,'customer_id'=>$customer->id,'order_number'=>$number,
                    'order_date'=>'2026-11-30','gst_treatment'=>'out_of_scope',
                    'lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price'=>10]],
                ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $first = SalesOrder::where('order_number','SO-CANCEL-1')->firstOrFail();
        $second = SalesOrder::where('order_number','SO-CANCEL-2')->firstOrFail();
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.orders.approve',$first->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_order_bin_allocations',['sales_order_id'=>$first->id,'status'=>'reserved']);
        $this->actingAs($creator)->withSession($session($creator))
            ->post(route('sales.orders.cancel',$first->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_order_bin_allocations',['sales_order_id'=>$first->id,'status'=>'released']);
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.orders.approve',$second->id))->assertRedirect()->assertSessionHasNoErrors();
    }


    public function test_cancelling_prepared_dispatch_returns_picked_stock_and_restores_bin_allocation(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller] = array_slice($this->fixture(), 0, 8);
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 5, 3, $creator->id, 'dispatch_cancel_opening');
        $session = fn ($user) => $this->sessionData($company, $user);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.store'), ['warehouse_id'=>$warehouse->id,'code'=>'PICK-DN-CANCEL','barcode'=>'BIN-DN-CANCEL','bin_type'=>'pick'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $bin = DB::table('warehouse_bins')->where('barcode','BIN-DN-CANCEL')->first();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.putaway'), ['warehouse_bin_id'=>$bin->id,'product_id'=>$product->id,'quantity'=>3])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($creator)->withSession($session($creator))
            ->post(route('sales.orders.store'), [
                'warehouse_id'=>$warehouse->id,'customer_id'=>$customer->id,'order_number'=>'SO-DN-CANCEL',
                'order_date'=>'2026-11-30','gst_treatment'=>'out_of_scope',
                'lines'=>[['product_id'=>$product->id,'quantity'=>2,'unit_price'=>10]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $order = SalesOrder::where('order_number','SO-DN-CANCEL')->firstOrFail();
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.orders.approve',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.orders.fulfill',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $order->refresh();
        $line = $order->lines()->firstOrFail();

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.store',$order->id), [
                'dispatch_number'=>'DN-CANCEL-001','lines'=>[['sales_order_line_id'=>$line->id,'quantity'=>2]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $manifest = \App\Models\SalesDispatch::where('dispatch_number','DN-CANCEL-001')->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.scan',$manifest->id), [
                'scan_code'=>$product->sku,'bin_barcode'=>$bin->barcode,'quantity'=>1,
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.cancel',$manifest->id), [
                'cancellation_reason'=>'Customer postponed delivery before goods left the warehouse.',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_dispatches', ['id'=>$manifest->id,'status'=>'cancelled']);
        $this->assertDatabaseHas('stock_bin_movements', [
            'warehouse_bin_id'=>$bin->id,'product_id'=>$product->id,'movement_type'=>'pick_return','quantity'=>1,
            'reference_type'=>'sales_dispatch_cancel','reference_id'=>$manifest->id,
        ]);
        $allocation = DB::table('sales_order_bin_allocations')->where('sales_order_id',$order->id)->where('warehouse_bin_id',$bin->id)->first();
        $this->assertSame(0.0, (float) $allocation->picked_quantity);
        $this->assertSame(3.0, (float) DB::table('stock_bin_movements')->where('warehouse_bin_id',$bin->id)->where('product_id',$product->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN movement_type IN ('putaway','pick_return') THEN quantity WHEN movement_type IN ('pick','transfer_out') THEN -quantity ELSE 0 END),0) AS balance")->value('balance'));
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->get(route('inventory.bins.index'))->assertOk()->assertSee('BIN-DN-CANCEL')->assertSee('3.000');
        $this->assertDatabaseHas('sales_dispatch_lines', ['sales_dispatch_id'=>$manifest->id,'picked_quantity'=>0]);

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.store',$order->id), [
                'dispatch_number'=>'DN-CANCEL-002','lines'=>[['sales_order_line_id'=>$line->id,'quantity'=>2]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_dispatches', ['dispatch_number'=>'DN-CANCEL-002','status'=>'prepared']);
    }


    public function test_short_pick_variance_requires_independent_review_and_adjusts_only_the_missing_quantity(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller] = array_slice($this->fixture(), 0, 8);
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 10, 3, $creator->id, 'short_pick_opening');
        $session = fn ($user) => $this->sessionData($company, $user);
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.store'), ['warehouse_id'=>$warehouse->id,'code'=>'PICK-SHORT','barcode'=>'BIN-SHORT','bin_type'=>'pick'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $bin = DB::table('warehouse_bins')->where('barcode','BIN-SHORT')->first();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.putaway'), ['warehouse_bin_id'=>$bin->id,'product_id'=>$product->id,'quantity'=>5])
            ->assertRedirect()->assertSessionHasNoErrors();

        [$order, $manifest, $line] = $this->prepareVarianceDispatch(
            $company, $warehouse, $customer, $product, $creator, $approver, $fulfiller, 5, 'SO-SHORT-001', 'DN-SHORT-001'
        );
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.variances.store',$manifest->id), [
                'sales_dispatch_line_id'=>$line->id,'variance_type'=>'short_pick','quantity'=>1,
                'source_bin_barcode'=>$bin->barcode,'reason'=>'Two units could not be located in the assigned pick face.',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $variance = DB::table('sales_dispatch_variances')->where('sales_dispatch_id',$manifest->id)->first();

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.variances.approve',$variance->id), ['review_notes'=>'Same person cannot review.'])
            ->assertForbidden();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.scan',$manifest->id), [
                'scan_code'=>$product->sku,'bin_barcode'=>$bin->barcode,'quantity'=>1,
            ])->assertSessionHasErrors('variance');
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.dispatches.variances.reject',$variance->id), ['review_notes'=>'First report needs a verified count.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_dispatch_variances',['id'=>$variance->id,'status'=>'rejected']);
        $this->assertSame(10.0, InventoryLedger::onHand($company->id,$warehouse->id,$product->id));

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.variances.store',$manifest->id), [
                'sales_dispatch_line_id'=>$line->id,'variance_type'=>'short_pick','quantity'=>2,
                'source_bin_barcode'=>$bin->barcode,'reason'=>'Confirmed two units missing after recount.',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $approvedVariance = DB::table('sales_dispatch_variances')->where('sales_dispatch_id',$manifest->id)->where('status','pending')->first();
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.dispatches.variances.approve',$approvedVariance->id), ['review_notes'=>'Verified missing stock; adjust warehouse inventory.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(3.0,(float) DB::table('sales_dispatch_lines')->where('id',$line->id)->value('quantity'));
        $this->assertSame(8.0,InventoryLedger::onHand($company->id,$warehouse->id,$product->id));
        $invoiceLine = DB::table('customer_invoice_lines')->where('customer_invoice_id',$order->customer_invoice_id)
            ->where('sales_order_line_id',$line->sales_order_line_id)->first();
        $this->assertSame(3.0,(float) $invoiceLine->quantity);
        $this->assertSame(30.0,(float) $invoiceLine->net_amount);
        $this->assertSame(30.0,(float) DB::table('customer_invoices')->where('id',$order->customer_invoice_id)->value('amount'));
        $this->assertDatabaseHas('stock_bin_movements',[
            'warehouse_bin_id'=>$bin->id,'product_id'=>$product->id,'movement_type'=>'cycle_count_out','quantity'=>2,
            'reference_type'=>'dispatch_variance','reference_id'=>$approvedVariance->id,
        ]);
        $this->assertDatabaseHas('stock_movements',[
            'company_id'=>$company->id,'product_id'=>$product->id,'movement_type'=>'adjustment_out',
            'reference_type'=>'dispatch_short_pick','reference_id'=>$approvedVariance->id,
        ]);

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.scan',$manifest->id),[
                'scan_code'=>$product->sku,'bin_barcode'=>$bin->barcode,'quantity'=>3,
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.dispatch',$manifest->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_dispatches',['id'=>$manifest->id,'status'=>'dispatched']);
        $this->assertSame(5.0,InventoryLedger::onHand($company->id,$warehouse->id,$product->id));
    }

    public function test_damaged_pick_variance_moves_stock_to_quarantine_only_after_independent_approval(): void
    {
        [$company, $branch, $warehouse, $customer, $product, $creator, $approver, $fulfiller] = array_slice($this->fixture(), 0, 8);
        InventoryLedger::record($company->id, $warehouse->id, $product->id, 'opening', 10, 3, $creator->id, 'damage_pick_opening');
        $session = fn ($user) => $this->sessionData($company, $user);
        foreach ([['PICK-DAMAGE','BIN-DAMAGE','pick'],['HOLD-DAMAGE','BIN-HOLD-DAMAGE','quarantine']] as [$code,$barcode,$type]) {
            $this->actingAs($fulfiller)->withSession($session($fulfiller))
                ->post(route('inventory.bins.store'),['warehouse_id'=>$warehouse->id,'code'=>$code,'barcode'=>$barcode,'bin_type'=>$type])
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $pick = DB::table('warehouse_bins')->where('barcode','BIN-DAMAGE')->first();
        $hold = DB::table('warehouse_bins')->where('barcode','BIN-HOLD-DAMAGE')->first();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('inventory.bins.putaway'),['warehouse_bin_id'=>$pick->id,'product_id'=>$product->id,'quantity'=>5])
            ->assertRedirect()->assertSessionHasNoErrors();

        [$order, $manifest, $line] = $this->prepareVarianceDispatch(
            $company, $warehouse, $customer, $product, $creator, $approver, $fulfiller, 5, 'SO-DAMAGE-001', 'DN-DAMAGE-001'
        );
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.variances.store',$manifest->id), [
                'sales_dispatch_line_id'=>$line->id,'variance_type'=>'damaged','quantity'=>2,
                'source_bin_barcode'=>$pick->barcode,'quarantine_bin_barcode'=>$hold->barcode,
                'reason'=>'Two units have cracked housings and are not safe to ship.',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $variance = DB::table('sales_dispatch_variances')->where('sales_dispatch_id',$manifest->id)->first();
        $this->assertSame(10.0,InventoryLedger::onHand($company->id,$warehouse->id,$product->id));
        $this->assertDatabaseMissing('stock_quarantine_cases',['reason'=>'Dispatch damage on '.$manifest->dispatch_number.': Two units have cracked housings and are not safe to ship.']);

        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.dispatches.variances.approve',$variance->id), ['review_notes'=>'Inspected and verified; isolate from sellable stock.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $approved = DB::table('sales_dispatch_variances')->where('id',$variance->id)->first();
        $this->assertSame('approved',$approved->status);
        $this->assertNotNull($approved->stock_quarantine_case_id);
        $this->assertDatabaseHas('stock_quarantine_cases',[
            'id'=>$approved->stock_quarantine_case_id,'status'=>'open','quantity'=>2,'source_bin_id'=>$pick->id,'quarantine_bin_id'=>$hold->id,
        ]);
        $this->assertDatabaseHas('stock_bin_movements',[
            'warehouse_bin_id'=>$pick->id,'product_id'=>$product->id,'movement_type'=>'quarantine_out','quantity'=>2,
        ]);
        $this->assertDatabaseHas('stock_bin_movements',[
            'warehouse_bin_id'=>$hold->id,'product_id'=>$product->id,'movement_type'=>'quarantine_in','quantity'=>2,
        ]);
        $this->assertSame(10.0,InventoryLedger::onHand($company->id,$warehouse->id,$product->id));
        $this->assertSame(3.0,(float) DB::table('sales_dispatch_lines')->where('id',$line->id)->value('quantity'));

        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.scan',$manifest->id),[
                'scan_code'=>$product->sku,'bin_barcode'=>$pick->barcode,'quantity'=>3,
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.dispatch',$manifest->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(7.0,InventoryLedger::onHand($company->id,$warehouse->id,$product->id));
        $this->assertDatabaseHas('sales_dispatches',['id'=>$manifest->id,'status'=>'dispatched']);
    }


    private function prepareVarianceDispatch(
        Company $company, Warehouse $warehouse, Customer $customer, Product $product,
        User $creator, User $approver, User $fulfiller, float $quantity,
        string $orderNumber, string $dispatchNumber
    ): array {
        $session = fn ($user) => $this->sessionData($company, $user);
        $this->actingAs($creator)->withSession($session($creator))
            ->post(route('sales.orders.store'), [
                'warehouse_id'=>$warehouse->id,'customer_id'=>$customer->id,'order_number'=>$orderNumber,
                'order_date'=>'2026-12-01','gst_treatment'=>'out_of_scope',
                'lines'=>[['product_id'=>$product->id,'quantity'=>$quantity,'unit_price'=>10]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $order = SalesOrder::where('order_number',$orderNumber)->firstOrFail();
        $this->actingAs($approver)->withSession($session($approver))
            ->post(route('sales.orders.approve',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.orders.fulfill',$order->id))->assertRedirect()->assertSessionHasNoErrors();
        $order->refresh();
        $line = $order->lines()->firstOrFail();
        $this->actingAs($fulfiller)->withSession($session($fulfiller))
            ->post(route('sales.dispatches.store',$order->id), [
                'dispatch_number'=>$dispatchNumber,'lines'=>[['sales_order_line_id'=>$line->id,'quantity'=>$quantity]],
            ])->assertRedirect()->assertSessionHasNoErrors();
        $dispatch = \App\Models\SalesDispatch::where('dispatch_number',$dispatchNumber)->firstOrFail();
        $dispatchLine = DB::table('sales_dispatch_lines')->where('sales_dispatch_id',$dispatch->id)->where('sales_order_line_id',$line->id)->first();
        return [$order,$dispatch,$dispatchLine];
    }

}
