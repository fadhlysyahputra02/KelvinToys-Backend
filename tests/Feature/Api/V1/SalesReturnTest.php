<?php

namespace Tests\Feature\Api\V1;

use App\Events\InventoryAvailabilityChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class SalesReturnTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-RTN-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Mainan Retur',
            'normalized_name' => 'mainan retur',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '90000.00',
            'sellable_stock' => 50,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'return_pending_inspection_stock' => 0,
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
    private function createFinalizedSale(User $admin, User $sales, array $lines): Sale
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('s-'.uniqid())->plainTextToken;

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'rtn-draft-'.uniqid(),
                'customer_name' => 'Toko Retur',
                'items' => array_map(fn (array $l): array => [
                    'product_id' => $l['product']->id,
                    'input_quantity' => $l['qty'],
                    'input_unit' => $l['unit'],
                ], $lines),
            ])
            ->assertCreated();

        $orderId = (int) $draft->json('data.order.id');
        $confirm = $this->withToken($salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'rtn-conf-'.uniqid(),
                'version' => (int) $draft->json('data.order.version'),
            ])
            ->assertOk();

        $confirmedVersion = (int) $confirm->json('data.order.version');
        $order = Order::query()->with('items')->findOrFail($orderId);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-'.uniqid())->plainTextToken;

        $discounts = collect($order->items)->values()->map(fn ($item, int $idx): array => [
            'order_item_id' => $item->id,
            'discount_amount' => $lines[$idx]['discount'] ?? '0.00',
        ])->all();

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize-preview", [
                'discounts' => $discounts,
            ])
            ->assertOk();

        $netTotal = (string) $preview->json('data.preview.totals.net_total');
        $fingerprint = (string) $preview->json('data.preview.preview_fingerprint');

        $fin = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize", [
                'idempotency_key' => 'rtn-fin-'.uniqid(),
                'expected_version' => $confirmedVersion,
                'preview_fingerprint' => $fingerprint,
                'acknowledge_below_cost' => true,
                'discounts' => $discounts,
                'payment' => [
                    'transfer_amount' => '0.00',
                    'cash_tendered' => $netTotal,
                ],
            ])
            ->assertCreated();

        return Sale::query()->with('items')->findOrFail((int) $fin->json('data.sale.id'));
    }

    public function test_partial_pcs_return_from_box_sale_cumulative_rounding_and_discount_allocation(): void
    {
        $admin = User::factory()->administrator()->create(['name' => 'Admin Retur']);
        $sales = User::factory()->sales()->create(['name' => 'Sales Retur']);

        // 1 box = 3 pcs, box price = 10000.00, discount = 1.00 => net = 9999.00 (3333.00/pcs)
        // Wait: use 100.00 net for 3 pcs => 1/3 = 33.33, 2/3 = 66.67, 3/3 = 100.00!
        $product = $this->createProduct([
            'pieces_per_box' => 3,
            'selling_price_box' => '130.00',
            'sellable_stock' => 30,
            'latest_cost_piece' => '20.00',
        ]);

        $sale = $this->createFinalizedSale($admin, $sales, [
            ['product' => $product, 'qty' => 1, 'unit' => 'box', 'discount' => '30.00'],
        ]);
        $saleItem = $sale->items->first();

        // Change master price & cost AFTER sale — must not affect return refund or cost snapshot
        $product->update([
            'selling_price_box' => '500.00',
            'latest_cost_piece' => '99.00',
        ]);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-rtn')->plainTextToken;

        // Return 1 of 3 pcs: round(100.00 * 1/3) = 33.33; gross: round(130.00 * 1/3) = 43.33; disc = 10.00
        $p1 = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 1]],
            ])
            ->assertOk()
            ->assertJsonPath('data.preview.totals.refund_due', '33.33')
            ->assertJsonPath('data.preview.totals.gross_return_total', '43.33')
            ->assertJsonPath('data.preview.totals.discount_allocated_total', '10.00')
            ->assertJsonPath('data.preview.totals.cost_reversal_total', '20.00');

        $r1 = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", [
                'idempotency_key' => 'rtn-step-1',
                'preview_fingerprint' => $p1->json('data.preview.preview_fingerprint'),
                'reason' => 'Rusak 1 pcs',
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 1]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.sales_return.refund_due', '33.33')
            ->assertJsonPath('data.sales_return.inspection_status', 'pending')
            ->assertJsonPath('data.sales_return.refund_status', 'pending')
            ->assertJsonPath('data.sales_return.overall_status', 'open');

        // Pending inspection must NOT increase sellable/available stock
        $product->refresh();
        // Fisik belum berkurang sebelum checklist; tersedia 30-3 reservasi.
        $this->assertSame(30, $product->sellable_stock);
        $this->assertSame(1, $product->return_pending_inspection_stock);
        $this->assertSame(27, $product->availableStock());

        // Return remaining 2 of 3 pcs: cum_net = 100.00 -> current = 66.67; cum_gross = 130.00 -> current = 86.67; disc = 20.00
        $p2 = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 2]],
            ])
            ->assertOk()
            ->assertJsonPath('data.preview.totals.refund_due', '66.67')
            ->assertJsonPath('data.preview.totals.gross_return_total', '86.67')
            ->assertJsonPath('data.preview.totals.discount_allocated_total', '20.00');

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", [
                'idempotency_key' => 'rtn-step-2',
                'preview_fingerprint' => $p2->json('data.preview.preview_fingerprint'),
                'reason' => 'Retur sisa 2 pcs',
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 2]],
            ])
            ->assertCreated();

        // Exceeding sold qty must be rejected
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'RETURN_QTY_EXCEEDED');

        // Original sale, payment, and invoice remain unchanged
        $sale->refresh();
        $this->assertSame('100.00', (string) $sale->net_total);
        $this->assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->count());
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/sales/{$sale->id}/invoice")
            ->assertOk()
            ->assertJsonPath('data.totals.net_total', '100.00');
    }

    public function test_net_zero_line_sets_refund_not_required_without_fake_refund(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $p1 = $this->createProduct(['selling_price_piece' => '10000.00', 'latest_cost_piece' => '5000.00']);
        $p2 = $this->createProduct(['selling_price_piece' => '10000.00', 'latest_cost_piece' => '5000.00']);

        // Line 1: 100% discounted (net = 0.00); Line 2: net = 10000.00 so total sale > 0
        $sale = $this->createFinalizedSale($admin, $sales, [
            ['product' => $p1, 'qty' => 2, 'unit' => 'pcs', 'discount' => '20000.00'],
            ['product' => $p2, 'qty' => 1, 'unit' => 'pcs', 'discount' => '0.00'],
        ]);
        $zeroLine = $sale->items->firstWhere('product_id', $p1->id);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-zero')->plainTextToken;

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $zeroLine->id, 'return_pieces' => 2]],
            ])
            ->assertOk()
            ->assertJsonPath('data.preview.totals.refund_due', '0.00')
            ->assertJsonPath('data.preview.totals.refund_required', false);

        $ret = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", [
                'idempotency_key' => 'rtn-zero-1',
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'reason' => 'Barang bonus rusak',
                'items' => [['sale_item_id' => $zeroLine->id, 'return_pieces' => 2]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.sales_return.refund_status', 'not_required')
            ->assertJsonPath('data.sales_return.refund_due', '0.00');

        $returnId = (int) $ret->json('data.sales_return.id');

        // Trying to record refund on not_required return is rejected
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/refund", [
                'idempotency_key' => 'rfd-zero-1',
                'expected_version' => 1,
                'cash_amount' => '0.00',
                'transfer_amount' => '0.00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'REFUND_NOT_REQUIRED');
    }

    public function test_partial_and_mixed_inspection_and_realtime_after_commit(): void
    {
        Event::fake([InventoryAvailabilityChanged::class]);

        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct(['sellable_stock' => 20, 'selling_price_piece' => '10000.00']);

        $sale = $this->createFinalizedSale($admin, $sales, [
            ['product' => $product, 'qty' => 5, 'unit' => 'pcs'],
        ]);
        $saleItem = $sale->items->first();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-insp')->plainTextToken;

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 5]],
            ])
            ->assertOk();

        $ret = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", [
                'idempotency_key' => 'rtn-insp-create',
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'reason' => 'Periksa kondisi',
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 5]],
            ])
            ->assertCreated();

        $returnId = (int) $ret->json('data.sales_return.id');
        $returnItemId = (int) $ret->json('data.sales_return.items.0.id');

        // Inspect 3 pcs first: 2 sellable + 1 unsellable (partial)
        $insp1 = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/inspect", [
                'idempotency_key' => 'insp-step-1',
                'expected_version' => 1,
                'notes' => 'Cek tahap 1',
                'items' => [[
                    'sales_return_item_id' => $returnItemId,
                    'sellable_pieces' => 2,
                    'unsellable_pieces' => 1,
                    'condition_notes' => '1 dus penyok',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.sales_return.inspection_status', 'partial')
            ->assertJsonPath('data.sales_return.overall_status', 'open')
            ->assertJsonPath('data.sales_return.total_inspected_pieces', 3)
            ->assertJsonPath('data.sales_return.total_pending_inspection_pieces', 2);

        Event::assertDispatched(InventoryAvailabilityChanged::class, function (InventoryAvailabilityChanged $event) use ($product): bool {
            return $event->productId === $product->id && $event->reason === 'return_inspection_sellable';
        });

        $product->refresh();
        // Retur sellable sebelum checklist = offset: fisik tetap 20,
        // tersedia 20 - 3 reservasi tersisa = 17.
        $this->assertSame(20, $product->sellable_stock);
        $this->assertSame(17, $product->availableStock());
        $this->assertSame(1, $product->unsellable_stock);
        $this->assertSame(2, $product->return_pending_inspection_stock);

        // Double inspect exceeding remaining 2 pcs must be rejected
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/inspect", [
                'idempotency_key' => 'insp-step-over',
                'expected_version' => 2,
                'notes' => 'Berlebih',
                'items' => [[
                    'sales_return_item_id' => $returnItemId,
                    'sellable_pieces' => 3,
                    'unsellable_pieces' => 0,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSPECTION_QTY_EXCEEDED');

        // Inspect remaining 2 pcs as unsellable -> inspection_status becomes completed, but overall_status still open until refund settled
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/inspect", [
                'idempotency_key' => 'insp-step-2',
                'expected_version' => 2,
                'notes' => 'Cek tahap 2',
                'items' => [[
                    'sales_return_item_id' => $returnItemId,
                    'sellable_pieces' => 0,
                    'unsellable_pieces' => 2,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.sales_return.inspection_status', 'completed')
            ->assertJsonPath('data.sales_return.overall_status', 'open');

        // Settle mixed refund -> overall_status becomes completed
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/refund", [
                'idempotency_key' => 'rfd-insp-1',
                'expected_version' => 3,
                'cash_amount' => '20000.00',
                'transfer_amount' => '30000.00',
                'transfer_reference' => 'BCA-RFD-1',
            ])
            ->assertOk()
            ->assertJsonPath('data.sales_return.refund_status', 'settled')
            ->assertJsonPath('data.sales_return.overall_status', 'completed')
            ->assertJsonPath('data.sales_return.refund.refund_method', 'mixed');
    }

    public function test_refund_validation_double_refund_idempotency_sales_scope_and_receipt(): void
    {
        $admin = User::factory()->administrator()->create(['name' => 'Admin A']);
        $salesA = User::factory()->sales()->create(['name' => 'Sales A']);
        $salesB = User::factory()->sales()->create(['name' => 'Sales B']);
        $product = $this->createProduct(['selling_price_piece' => '15000.00', 'latest_cost_piece' => '8000.00']);

        $sale = $this->createFinalizedSale($admin, $salesA, [
            ['product' => $product, 'qty' => 2, 'unit' => 'pcs'],
        ]);
        $saleItem = $sale->items->first();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-rfd')->plainTextToken;

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 2]],
            ])
            ->assertOk();

        $createPayload = [
            'idempotency_key' => 'rtn-idemp-key',
            'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
            'reason' => 'Salah kirim',
            'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 2]],
        ];

        $r1 = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", $createPayload)
            ->assertCreated()
            ->assertJsonPath('data.idempotent_replay', false);

        // Idempotent replay with same key & payload returns 200 without creating second return
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", $createPayload)
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.sales_return.id', $r1->json('data.sales_return.id'));

        $returnId = (int) $r1->json('data.sales_return.id');

        // Under/over refund rejected
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/refund", [
                'idempotency_key' => 'rfd-bad-amt',
                'expected_version' => 1,
                'cash_amount' => '10000.00',
                'transfer_amount' => '0.00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_REFUND_AMOUNT');

        // Exact cash refund succeeds
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/refund", [
                'idempotency_key' => 'rfd-ok-1',
                'expected_version' => 1,
                'cash_amount' => '30000.00',
                'transfer_amount' => '0.00',
            ])
            ->assertOk()
            ->assertJsonPath('data.sales_return.refund.refund_method', 'cash');

        // Double refund with different idempotency key rejected
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/refund", [
                'idempotency_key' => 'rfd-ok-2',
                'expected_version' => 2,
                'cash_amount' => '30000.00',
                'transfer_amount' => '0.00',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RETURN_ALREADY_REFUNDED');

        // Bukti Retur has no cost/HPP/profit
        $receipt = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/returns/{$returnId}/receipt")
            ->assertOk()
            ->assertJsonPath('data.document_title', 'Bukti Retur')
            ->assertJsonPath('data.totals.refund_due', '30000.00')
            ->assertJsonPath('data.totals.refund_paid', '30000.00');
        $this->assertArrayNotHasKey('cost_reversal_total', $receipt->json('data'));
        $this->assertArrayNotHasKey('unit_cost_snapshot', $receipt->json('data.items.0'));

        // Sales A sees own return WITHOUT cost/HPP; Sales B is forbidden
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesAToken = $salesA->createToken('sa')->plainTextToken;
        $salesDetail = $this->withToken($salesAToken)
            ->getJson("/api/v1/returns/{$returnId}")
            ->assertOk();
        $this->assertArrayNotHasKey('cost_reversal_total', $salesDetail->json('data.sales_return'));
        $this->assertArrayNotHasKey('unit_cost_snapshot', $salesDetail->json('data.sales_return.items.0'));

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesBToken = $salesB->createToken('sb')->plainTextToken;
        $this->withToken($salesBToken)
            ->getJson("/api/v1/returns/{$returnId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_concurrent_returns_respect_sold_qty_on_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only concurrency lock test.');
        }

        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct(['sellable_stock' => 20, 'selling_price_piece' => '10000.00']);

        $sale = $this->createFinalizedSale($admin, $sales, [
            ['product' => $product, 'qty' => 2, 'unit' => 'pcs'],
        ]);
        $saleItem = $sale->items->first();

        /** @var ReturnService $service */
        $service = app(ReturnService::class);
        $preview = $service->preview($sale->id, [
            ['sale_item_id' => $saleItem->id, 'return_pieces' => 2],
        ]);
        $fingerprint = $preview['preview_fingerprint'];

        $first = $service->postReturn(
            $sale->id,
            'conc-rtn-1',
            $fingerprint,
            'Retur 1',
            null,
            [['sale_item_id' => $saleItem->id, 'return_pieces' => 2]],
            $admin
        );
        $this->assertArrayHasKey('sales_return', $first);

        // Second request using the same stale fingerprint (simulating concurrent race) must fail with 409 RETURN_PREVIEW_STALE
        $second = $service->postReturn(
            $sale->id,
            'conc-rtn-2',
            $fingerprint,
            'Retur 2',
            null,
            [['sale_item_id' => $saleItem->id, 'return_pieces' => 2]],
            $admin
        );
        $this->assertArrayHasKey('error', $second);
        $this->assertSame('RETURN_QTY_EXCEEDED', $second['error']['code']);
        $this->assertSame(1, SalesReturn::query()->where('sale_id', $sale->id)->count());
    }
}
