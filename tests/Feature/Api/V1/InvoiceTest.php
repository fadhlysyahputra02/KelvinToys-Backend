<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-INV-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Mainan Invoice',
            'normalized_name' => 'mainan invoice',
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '110000.00',
            'sellable_stock' => 100,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'latest_cost_piece' => '6000.00',
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    /**
     * @param  array<int, array{product: Product, qty: int, unit: string, discount?: string}>  $lines
     */
    private function createAndFinalizeOrder(
        User $admin,
        User $sales,
        array $lines,
        array $payment = [],
        ?Customer $customer = null,
        string $manualCustomerName = 'Toko Invoice',
    ): Sale {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('sales-'.uniqid())->plainTextToken;

        $draftPayload = [
            'idempotency_key' => 'inv-draft-'.uniqid(),
            'items' => array_map(fn (array $line): array => [
                'product_id' => $line['product']->id,
                'input_quantity' => $line['qty'],
                'input_unit' => $line['unit'],
            ], $lines),
        ];

        if ($customer !== null) {
            $draftPayload['customer_id'] = $customer->id;
        } else {
            $draftPayload['customer_name'] = $manualCustomerName;
        }

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', $draftPayload)
            ->assertCreated();

        $orderId = (int) $draft->json('data.order.id');
        $version = (int) $draft->json('data.order.version');

        $confirm = $this->withToken($salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'inv-confirm-'.uniqid(),
                'version' => $version,
            ])
            ->assertOk();

        $confirmedVersion = (int) $confirm->json('data.order.version');
        $order = Order::query()->with('items')->findOrFail($orderId);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-'.uniqid())->plainTextToken;

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize-preview", [
                'version' => $confirmedVersion,
                'discounts' => collect($order->items)->values()->map(function ($item, int $idx) use ($lines): array {
                    return [
                        'order_item_id' => $item->id,
                        'discount_amount' => $lines[$idx]['discount'] ?? '0.00',
                    ];
                })->all(),
            ])
            ->assertOk();

        $netTotal = (string) $preview->json('data.preview.totals.net_total');
        $fingerprint = (string) $preview->json('data.preview.preview_fingerprint');

        $defaultPayment = [
            'transfer_amount' => '0.00',
            'cash_tendered' => $netTotal,
        ];

        $finalResponse = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize", [
                'idempotency_key' => 'inv-fin-'.uniqid(),
                'expected_version' => $confirmedVersion,
                'preview_fingerprint' => $fingerprint,
                'discounts' => collect($order->items)->values()->map(function ($item, int $idx) use ($lines): array {
                    return [
                        'order_item_id' => $item->id,
                        'discount_amount' => $lines[$idx]['discount'] ?? '0.00',
                    ];
                })->all(),
                'payment' => array_merge($defaultPayment, $payment),
            ])
            ->assertCreated();

        return Sale::query()->findOrFail((int) $finalResponse->json('data.sale.id'));
    }

    public function test_admin_can_access_finalized_invoice_without_cost_profit_or_si_number(): void
    {
        $admin = User::factory()->administrator()->create(['name' => 'Admin Toko']);
        $sales = User::factory()->sales()->create(['name' => 'Budi Sales']);
        $product = $this->createProduct([
            'item_code' => 'KT-A01',
            'name' => 'Mobil Remote',
            'pieces_per_box' => 6,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '84000.00',
            'latest_cost_piece' => '9000.00',
        ]);

        $sale = $this->createAndFinalizeOrder(
            $admin,
            $sales,
            [
                ['product' => $product, 'qty' => 2, 'unit' => 'box', 'discount' => '8000.00'],
            ],
            [
                'transfer_amount' => '0.00',
                'cash_tendered' => '200000.00',
            ]
        );

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-read')->plainTextToken;

        $response = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$sale->id}/invoice")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.store.name', 'Kelvin Toys')
            ->assertJsonPath('data.transaction_id', $sale->id)
            ->assertJsonPath('data.order_id', $sale->order_id)
            ->assertJsonPath('data.sales_name', 'Budi Sales')
            ->assertJsonPath('data.sales_name_is_snapshot', true)
            ->assertJsonPath('data.customer_name', 'Toko Invoice')
            ->assertJsonPath('data.item_count', 1)
            ->assertJsonPath('data.items.0.line_number', 1)
            ->assertJsonPath('data.items.0.item_code', 'KT-A01')
            ->assertJsonPath('data.items.0.name', 'Mobil Remote')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.items.0.unit', 'box')
            ->assertJsonPath('data.items.0.pieces_per_box', 6)
            ->assertJsonPath('data.items.0.total_pieces', 12)
            ->assertJsonPath('data.items.0.unit_price', '84000.00')
            ->assertJsonPath('data.items.0.gross_line_amount', '168000.00')
            ->assertJsonPath('data.items.0.discount_amount', '8000.00')
            ->assertJsonPath('data.items.0.net_line_amount', '160000.00')
            ->assertJsonPath('data.totals.subtotal_before_discount', '168000.00')
            ->assertJsonPath('data.totals.discount_total', '8000.00')
            ->assertJsonPath('data.totals.net_total', '160000.00')
            ->assertJsonPath('data.totals.cash_applied', '160000.00')
            ->assertJsonPath('data.totals.transfer_amount', '0.00')
            ->assertJsonPath('data.totals.cash_tendered', '200000.00')
            ->assertJsonPath('data.totals.change_amount', '40000.00');

        $data = $response->json('data');
        $this->assertArrayNotHasKey('si_number', $data);
        $this->assertArrayNotHasKey('cost_total', $data);
        $this->assertArrayNotHasKey('gross_profit', $data);
        $this->assertArrayNotHasKey('cost_total', $data['totals']);
        $this->assertArrayNotHasKey('gross_profit', $data['totals']);
        $this->assertArrayNotHasKey('unit_cost_snapshot', $data['items'][0]);
        $this->assertArrayNotHasKey('line_cost_total', $data['items'][0]);
        $this->assertArrayNotHasKey('line_gross_profit', $data['items'][0]);

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/orders/{$sale->order_id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.transaction_id', $sale->id);

        $this->assertDatabaseHas('audit_logs', [
            'target_type' => 'sale',
            'entity_id' => $sale->id,
            'action' => 'invoice.accessed',
        ]);
    }

    public function test_sales_is_rejected_from_invoice_endpoints_but_keeps_sales_detail_access(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct();

        $sale = $this->createAndFinalizeOrder($admin, $sales, [
            ['product' => $product, 'qty' => 1, 'unit' => 'pcs'],
        ]);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('sales-check')->plainTextToken;

        $this->withToken($salesToken)
            ->getJson("/api/v1/admin/sales/{$sale->id}/invoice")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($salesToken)
            ->getJson("/api/v1/admin/orders/{$sale->order_id}/invoice")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($salesToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/invoice-events", [
                'action' => 'print_requested',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // Sales still retains existing /api/v1/sales/{id} access without cost fields
        $this->withToken($salesToken)
            ->getJson("/api/v1/sales/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('data.sale.id', $sale->id);
    }

    public function test_master_changes_after_finalization_do_not_alter_invoice_snapshot(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create(['name' => 'Siti Snapshot']);
        $customer = Customer::query()->create([
            'name' => 'Toko Jaya Lama',
            'normalized_name' => 'toko jaya lama',
            'is_active' => true,
            'version' => 1,
        ]);
        $product = $this->createProduct([
            'item_code' => 'KT-SNAP-1',
            'name' => 'Boneka Lama',
            'selling_price_piece' => '12000.00',
            'latest_cost_piece' => '5000.00',
        ]);

        $sale = $this->createAndFinalizeOrder(
            $admin,
            $sales,
            [['product' => $product, 'qty' => 2, 'unit' => 'pcs']],
            customer: $customer
        );

        // Mutate master product, customer, and sales user name after finalization
        $product->update([
            'item_code' => 'KT-SNAP-NEW',
            'name' => 'Boneka Baru',
            'selling_price_piece' => '99000.00',
            'latest_cost_piece' => '80000.00',
        ]);
        $customer->update(['name' => 'Toko Jaya Baru']);
        $sales->update(['name' => 'Siti Berubah']);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-snap')->plainTextToken;

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$sale->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'Toko Jaya Lama')
            ->assertJsonPath('data.sales_name', 'Siti Snapshot')
            ->assertJsonPath('data.sales_name_is_snapshot', true)
            ->assertJsonPath('data.items.0.item_code', 'KT-SNAP-1')
            ->assertJsonPath('data.items.0.name', 'Boneka Lama')
            ->assertJsonPath('data.items.0.unit_price', '12000.00')
            ->assertJsonPath('data.totals.net_total', '24000.00');
    }

    public function test_all_items_over_15_are_returned_in_deterministic_order_without_pagination_truncation(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();

        $lines = [];
        for ($i = 1; $i <= 18; $i++) {
            $lines[] = [
                'product' => $this->createProduct([
                    'item_code' => sprintf('KT-BULK-%02d', $i),
                    'name' => sprintf('Produk %02d', $i),
                ]),
                'qty' => 1,
                'unit' => 'pcs',
            ];
        }

        $sale = $this->createAndFinalizeOrder($admin, $sales, $lines);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-bulk')->plainTextToken;

        $response = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$sale->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.item_count', 18);

        $items = $response->json('data.items');
        $this->assertCount(18, $items);
        $this->assertSame(1, $items[0]['line_number']);
        $this->assertSame('KT-BULK-01', $items[0]['item_code']);
        $this->assertSame(18, $items[17]['line_number']);
        $this->assertSame('KT-BULK-18', $items[17]['item_code']);
    }

    public function test_transfer_and_mixed_payments_and_repeated_reads_do_not_mutate_stock_or_dates(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct([
            'sellable_stock' => 20,
            'selling_price_piece' => '10000.00',
            'latest_cost_piece' => '5000.00',
        ]);

        // Transfer full
        $transferSale = $this->createAndFinalizeOrder(
            $admin,
            $sales,
            [['product' => $product, 'qty' => 3, 'unit' => 'pcs']],
            [
                'transfer_amount' => '30000.00',
                'cash_tendered' => '0.00',
                'transfer_reference' => 'BCA-REF-001',
            ]
        );

        // Mixed payment with change
        $mixedSale = $this->createAndFinalizeOrder(
            $admin,
            $sales,
            [['product' => $product, 'qty' => 4, 'unit' => 'pcs', 'discount' => '5000.00']],
            [
                'transfer_amount' => '15000.00',
                'cash_tendered' => '50000.00',
                'transfer_reference' => 'MDR-REF-002',
            ]
        );

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-pay')->plainTextToken;

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$transferSale->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.totals.payment_method', 'transfer')
            ->assertJsonPath('data.totals.transfer_amount', '30000.00')
            ->assertJsonPath('data.totals.cash_applied', '0.00')
            ->assertJsonPath('data.totals.cash_tendered', '0.00')
            ->assertJsonPath('data.totals.change_amount', '0.00')
            ->assertJsonPath('data.totals.transfer_reference', 'BCA-REF-001');

        $mixedFirst = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$mixedSale->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.totals.payment_method', 'mixed')
            ->assertJsonPath('data.totals.subtotal_before_discount', '40000.00')
            ->assertJsonPath('data.totals.discount_total', '5000.00')
            ->assertJsonPath('data.totals.net_total', '35000.00')
            ->assertJsonPath('data.totals.transfer_amount', '15000.00')
            ->assertJsonPath('data.totals.cash_applied', '20000.00')
            ->assertJsonPath('data.totals.cash_tendered', '50000.00')
            ->assertJsonPath('data.totals.change_amount', '30000.00');

        // Advance time and re-read: transaction_at stays finalized_at, stock & payments unchanged
        Carbon::setTestNow(now()->addDays(2));
        $mixedSecond = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$mixedSale->id}/invoice")
            ->assertOk();
        Carbon::setTestNow();

        $this->assertSame($mixedFirst->json('data.transaction_at'), $mixedSecond->json('data.transaction_at'));
        // Fisik belum berkurang (checklist belum lengkap); reservasi menahan.
        $this->assertSame(20, $product->fresh()->sellable_stock);
        $this->assertSame(7, $product->fresh()->reserved_stock);
        $this->assertSame(2, SalePayment::query()->count());
    }

    public function test_unfinalized_order_and_missing_sale_are_rejected(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('sales-unfin')->plainTextToken;

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'unfin-draft-'.uniqid(),
                'items' => [['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs']],
            ])
            ->assertCreated();
        $orderId = (int) $draft->json('data.order.id');

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-unfin')->plainTextToken;

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/orders/{$orderId}/invoice")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ORDER_NOT_FINALIZED');

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/sales/999999/invoice')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'SALE_NOT_FOUND');
    }

    public function test_invoice_audit_events_validate_action_and_never_claim_physical_print_success(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct();

        $sale = $this->createAndFinalizeOrder($admin, $sales, [
            ['product' => $product, 'qty' => 2, 'unit' => 'pcs'],
        ]);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('admin-evt')->plainTextToken;

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/invoice-events", [
                'action' => 'print_requested',
                'channel' => 'pdf',
            ])
            ->assertCreated()
            ->assertJsonPath('data.action', 'print_requested')
            ->assertJsonPath('data.audit_recorded', true);

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/invoice-events", [
                'action' => 'download_requested',
                'channel' => 'pdf',
            ])
            ->assertCreated()
            ->assertJsonPath('data.action', 'download_requested');

        // Arbitrary event name must be rejected
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/invoice-events", [
                'action' => 'physically_printed_ok',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $printAudit = AuditLog::query()
            ->where('target_type', 'sale')
            ->where('entity_id', $sale->id)
            ->where('action', 'invoice.print_requested')
            ->first();

        $this->assertNotNull($printAudit);
        $this->assertFalse($printAudit->changes['physical_print_confirmed']);
        $this->assertSame(100, $product->fresh()->sellable_stock); // checklist belum lengkap
    }
}
