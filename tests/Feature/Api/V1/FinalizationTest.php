<?php

namespace Tests\Feature\Api\V1;

use App\Events\InventoryAvailabilityChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockHold;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\FinalizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class FinalizationTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-FIN-'.strtoupper(substr(uniqid(), -5)),
            'name' => 'Mainan Finalisasi',
            'normalized_name' => 'mainan finalisasi',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 10,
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

    private function createConfirmedOrder(User $sales, Product $product, int $qty = 6, string $unit = 'pcs'): Order
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $token = $sales->createToken('s-'.uniqid())->plainTextToken;
        $draft = $this->withToken($token)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'fin-draft-'.uniqid(),
                'customer_name' => 'Toko Final',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => $qty, 'input_unit' => $unit],
                ],
            ])
            ->assertStatus(201);

        $orderId = (int) $draft->json('data.order.id');

        $this->withToken($token)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'fin-conf-'.uniqid(),
                'version' => 1,
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];

        return Order::query()->with('items')->findOrFail($orderId);
    }

    public function test_cash_with_change_preserves_other_bookings_and_immutable_snapshots(): void
    {
        Event::fake([InventoryAvailabilityChanged::class]);

        $salesA = User::factory()->sales()->create(['name' => 'Sales A']);
        $salesB = User::factory()->sales()->create(['name' => 'Sales B']);
        $admin = User::factory()->administrator()->create(['name' => 'Admin Final']);
        $adminToken = $admin->createToken('admin')->plainTextToken;

        // sellable=10, order A=6 confirmed, temp hold B=2 -> available=2
        $product = $this->createProduct(['item_code' => 'KT-FIN-01', 'sellable_stock' => 10, 'latest_cost_piece' => '6000.00']);
        $orderA = $this->createConfirmedOrder($salesA, $product, 6, 'pcs');

        $salesBToken = $salesB->createToken('sb')->plainTextToken;
        $draftB = $this->withToken($salesBToken)->postJson('/api/v1/orders', ['idempotency_key' => 'fin-b-create'])->assertStatus(201);
        $this->withToken($salesBToken)->putJson('/api/v1/orders/'.$draftB->json('data.order.id').'/hold-line', [
            'idempotency_key' => 'fin-b-hold',
            'version' => 1,
            'product_id' => $product->id,
            'input_quantity' => 2,
            'input_unit' => 'pcs',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];

        // Master selling price changes AFTER confirm -> does NOT change confirmed order price (10000.00)
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 1,
                'selling_price_piece' => '15000.00',
            ])
            ->assertOk();

        // Preview with 5000.00 line discount (gross 60000.00 - 5000.00 = net 55000.00; cost = 36000.00; profit = 19000.00)
        $itemId = $orderA->items->first()->id;
        $previewRes = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderA->id}/finalize-preview", [
                'discounts' => [
                    ['order_item_id' => $itemId, 'discount_amount' => '5000.00'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.preview.totals.gross_total', '60000.00')
            ->assertJsonPath('data.preview.totals.discount_total', '5000.00')
            ->assertJsonPath('data.preview.totals.net_total', '55000.00')
            ->assertJsonPath('data.preview.totals.cost_total', '36000.00')
            ->assertJsonPath('data.preview.totals.gross_profit', '19000.00');

        $fingerprint = (string) $previewRes->json('data.preview.preview_fingerprint');

        // Finalize with cash_tendered=100000.00 -> cash_applied=55000.00, change=45000.00
        $finalizePayload = [
            'idempotency_key' => 'fin-submit-a-001',
            'expected_version' => 2,
            'preview_fingerprint' => $fingerprint,
            'discounts' => [
                ['order_item_id' => $itemId, 'discount_amount' => '5000.00'],
            ],
            'payment' => [
                'transfer_amount' => '0.00',
                'cash_tendered' => '100000.00',
            ],
        ];

        $finRes = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderA->id}/finalize", $finalizePayload)
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.sale.payment.payment_method', 'cash')
            ->assertJsonPath('data.sale.payment.cash_applied', '55000.00')
            ->assertJsonPath('data.sale.payment.change_amount', '45000.00')
            ->assertJsonPath('data.sale.sales_owner.id', $salesA->id)
            ->assertJsonPath('data.sale.finalized_by.id', $admin->id);

        $saleId = (int) $finRes->json('data.sale.id');

        // Replay with same key returns 200 OK
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderA->id}/finalize", $finalizePayload)
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.sale.id', $saleId);

        // Different key for same order rejected (409 ORDER_ALREADY_FINALIZED)
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderA->id}/finalize", array_merge($finalizePayload, [
                'idempotency_key' => 'fin-submit-a-different',
                'expected_version' => 3,
            ]))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ORDER_ALREADY_FINALIZED');

        // Lookup sale_id via order detail (timeout recovery)
        $this->withToken($adminToken)
            ->getJson("/api/v1/orders/{$orderA->id}")
            ->assertOk()
            ->assertJsonPath('data.order.status', 'finalized')
            ->assertJsonPath('data.order.sale_id', $saleId);

        // Finalize tidak mengurangi stok fisik: sellable tetap 10,
        // reservasi 6 menahan, temp B=2, available=2.
        $product->refresh();
        $this->assertSame(10, $product->sellable_stock);
        $this->assertSame(6, $product->reserved_stock);
        $this->assertSame(2, $product->activeTemporaryHeldStock());
        $this->assertSame(2, $product->availableStock());
        $this->assertSame(StockReservation::STATUS_FULFILLED, StockReservation::query()->where('order_id', $orderA->id)->firstOrFail()->status);
        $this->assertSame(0, StockMovement::query()->where('reference_type', 'sale')->where('reference_id', $saleId)->count());

        // Checklist lengkap mengurangi tepat sekali: sellable 4.
        $detail = $this->withToken($adminToken)
            ->getJson("/api/v1/checklists/{$orderA->id}")->assertOk();
        $checklistItemId = (int) $detail->json('data.checklist_detail.groups.0.items.0.id');
        $this->withToken($adminToken)
            ->patchJson("/api/v1/checklists/{$orderA->id}/items/{$checklistItemId}", ['is_checked' => true])
            ->assertOk();
        $this->withToken($adminToken)
            ->postJson("/api/v1/checklists/{$orderA->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.stock_deduction.deducted_pieces', 6);
        $product->refresh();
        $this->assertSame(4, $product->sellable_stock);
        $this->assertSame(0, $product->reserved_stock);
        $this->assertSame(-6, StockMovement::query()
            ->where('movement_type', StockMovement::TYPE_CHECKLIST_DEDUCTION)
            ->where('product_id', $product->id)->firstOrFail()->quantity_delta);

        // Master cost changes later -> old sale snapshot untouched
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 2,
                'latest_cost_piece' => '9000.00',
                'reason' => 'Harga naik',
            ])
            ->assertOk();

        $this->assertSame('36000.00', (string) Sale::query()->findOrFail($saleId)->cost_total);

        // Existing revise & cancel endpoints reject finalized order
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/orders/{$orderA->id}", [
                'idempotency_key' => 'rev-final-fail',
                'version' => 3,
                'reason' => 'Coba revisi final',
                'items' => [['product_id' => $product->id, 'input_quantity' => 5, 'input_unit' => 'pcs']],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ORDER_STATUS');

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderA->id}/cancel", [
                'idempotency_key' => 'can-final-fail',
                'version' => 3,
                'reason' => 'Coba batal final',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ORDER_STATUS');

        Event::assertDispatched(InventoryAvailabilityChanged::class, fn ($e) => $e->reason === 'order_finalized');
    }

    public function test_transfer_mixed_payment_validations_below_cost_and_stale_preview_conflict(): void
    {
        $sales = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $product = $this->createProduct(['item_code' => 'KT-FIN-02', 'sellable_stock' => 20, 'latest_cost_piece' => '8000.00']);
        $order = $this->createConfirmedOrder($sales, $product, 5, 'pcs'); // gross 50000.00, cost 40000.00
        $itemId = $order->items->first()->id;

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize-preview")
            ->assertOk();
        $fingerprint = (string) $preview->json('data.preview.preview_fingerprint');

        // Master cost changes after preview -> 409 FINALIZE_PREVIEW_STALE
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 1,
                'latest_cost_piece' => '9000.00',
                'reason' => 'Cost berubah',
            ])
            ->assertOk();

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'stale-fp-001',
                'expected_version' => 2,
                'preview_fingerprint' => $fingerprint,
                'payment' => ['transfer_amount' => '50000.00', 'cash_tendered' => '0.00'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'FINALIZE_PREVIEW_STALE');

        // Refresh preview with discount 10000.00 -> net 40000.00, cost = 45000.00 -> below cost!
        $preview2 = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize-preview", [
                'discounts' => [['order_item_id' => $itemId, 'discount_amount' => '10000.00']],
            ])
            ->assertOk()
            ->assertJsonPath('data.preview.items.0.below_cost', true);
        $fp2 = (string) $preview2->json('data.preview.preview_fingerprint');

        // Below cost without acknowledge -> 422 BELOW_COST_CONFIRMATION_REQUIRED
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'below-cost-001',
                'expected_version' => 2,
                'preview_fingerprint' => $fp2,
                'discounts' => [['order_item_id' => $itemId, 'discount_amount' => '10000.00']],
                'payment' => ['transfer_amount' => '40000.00', 'cash_tendered' => '0.00'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BELOW_COST_CONFIRMATION_REQUIRED');

        // Full transfer with non-zero cash_tendered -> 422 INVALID_PAYMENT
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'bad-transfer-cash-001',
                'expected_version' => 2,
                'preview_fingerprint' => $fp2,
                'discounts' => [['order_item_id' => $itemId, 'discount_amount' => '10000.00']],
                'acknowledge_below_cost' => true,
                'payment' => ['transfer_amount' => '40000.00', 'cash_tendered' => '1000.00'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_PAYMENT');

        // Transfer > net_total -> 422 INVALID_PAYMENT
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'excess-transfer-001',
                'expected_version' => 2,
                'preview_fingerprint' => $fp2,
                'discounts' => [['order_item_id' => $itemId, 'discount_amount' => '10000.00']],
                'acknowledge_below_cost' => true,
                'payment' => ['transfer_amount' => '45000.00', 'cash_tendered' => '0.00'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_PAYMENT');

        // Zero net payable (discount == gross) -> 422 ZERO_PAYABLE_NOT_ALLOWED
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'zero-net-001',
                'expected_version' => 2,
                'preview_fingerprint' => $fp2,
                'discounts' => [['order_item_id' => $itemId, 'discount_amount' => '50000.00']],
                'acknowledge_below_cost' => true,
                'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '0.00'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ZERO_PAYABLE_NOT_ALLOWED');

        // Valid mixed payment: net 40000.00 = transfer 15000.00 + cash_applied 25000.00 (tendered 30000.00 -> change 5000.00)
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'mixed-ok-001',
                'expected_version' => 2,
                'preview_fingerprint' => $fp2,
                'discounts' => [['order_item_id' => $itemId, 'discount_amount' => '10000.00']],
                'acknowledge_below_cost' => true,
                'payment' => [
                    'transfer_amount' => '15000.00',
                    'cash_tendered' => '30000.00',
                    'transfer_reference' => 'BCA-REF-8821',
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.sale.payment.payment_method', 'mixed')
            ->assertJsonPath('data.sale.payment.cash_applied', '25000.00')
            ->assertJsonPath('data.sale.payment.change_amount', '5000.00')
            ->assertJsonPath('data.sale.payment.transfer_reference', 'BCA-REF-8821');
    }

    public function test_null_cost_rejected_zero_cost_allowed_sales_role_scoped_and_rollback_on_failure(): void
    {
        $sales1 = User::factory()->sales()->create();
        $sales2 = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $sales1Token = $sales1->createToken('s1')->plainTextToken;
        $sales2Token = $sales2->createToken('s2')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;

        $nullCostProd = $this->createProduct(['item_code' => 'KT-NULL-C', 'latest_cost_piece' => null]);
        $orderNull = $this->createConfirmedOrder($sales1, $nullCostProd, 2, 'pcs');

        // Sales rejected on admin finalize endpoints
        $this->withToken($sales1Token)->postJson("/api/v1/admin/orders/{$orderNull->id}/finalize-preview")->assertStatus(403);
        $this->withToken($sales1Token)->postJson("/api/v1/admin/orders/{$orderNull->id}/finalize", [])->assertStatus(403);

        // Null cost rejected (422 COST_NOT_SET)
        $this->app['auth']->forgetGuards();
        $prevNull = $this->withToken($adminToken)->postJson("/api/v1/admin/orders/{$orderNull->id}/finalize-preview")->assertOk();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderNull->id}/finalize", [
                'idempotency_key' => 'null-cost-001',
                'expected_version' => 2,
                'preview_fingerprint' => $prevNull->json('data.preview.preview_fingerprint'),
                'payment' => ['transfer_amount' => '20000.00', 'cash_tendered' => '0.00'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'COST_NOT_SET');

        // Zero cost ("0.00") is valid
        $zeroCostProd = $this->createProduct(['item_code' => 'KT-ZERO-C', 'latest_cost_piece' => '0.00']);
        $orderZero = $this->createConfirmedOrder($sales1, $zeroCostProd, 2, 'pcs');
        $prevZero = $this->withToken($adminToken)->postJson("/api/v1/admin/orders/{$orderZero->id}/finalize-preview")->assertOk();

        $saleZero = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderZero->id}/finalize", [
                'idempotency_key' => 'zero-cost-fin-001',
                'expected_version' => 2,
                'preview_fingerprint' => $prevZero->json('data.preview.preview_fingerprint'),
                'payment' => ['transfer_amount' => '20000.00', 'cash_tendered' => '0.00'],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.sale.cost_total', '0.00')
            ->assertJsonPath('data.sale.gross_profit', '20000.00');

        $saleId = (int) $saleZero->json('data.sale.id');

        // Sales1 sees own sale WITHOUT cost/profit fields; Sales2 gets 403
        $this->app['auth']->forgetGuards();
        $this->withToken($sales1Token)
            ->getJson("/api/v1/sales/{$saleId}")
            ->assertOk()
            ->assertJsonPath('data.sale.net_total', '20000.00')
            ->assertJsonMissingPath('data.sale.cost_total')
            ->assertJsonMissingPath('data.sale.gross_profit')
            ->assertJsonMissingPath('data.sale.items.0.unit_cost_snapshot')
            ->assertJsonMissingPath('data.sale.items.0.line_cost_total');

        $this->app['auth']->forgetGuards();
        $this->withToken($sales2Token)->getJson("/api/v1/sales/{$saleId}")->assertStatus(403);

        // Rollback test if SalePayment insert fails mid-transaction
        $this->app['auth']->forgetGuards();
        $rbProd = $this->createProduct(['item_code' => 'KT-FIN-RB', 'latest_cost_piece' => '5000.00']);
        $orderRb = $this->createConfirmedOrder($sales1, $rbProd, 3, 'pcs');
        $prevRb = $this->withToken($adminToken)->postJson("/api/v1/admin/orders/{$orderRb->id}/finalize-preview")->assertOk();

        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into `sale_payments`') || str_contains($query->sql, 'insert into "sale_payments"')) {
                throw new \RuntimeException('Simulated DB failure on sale_payments');
            }
        });

        try {
            app(FinalizationService::class)->finalize(
                orderId: $orderRb->id,
                idempotencyKey: 'fin-rb-001',
                data: [
                    'expected_version' => 2,
                    'preview_fingerprint' => $prevRb->json('data.preview.preview_fingerprint'),
                    'payment' => ['transfer_amount' => '30000.00', 'cash_tendered' => '0.00'],
                ],
                actor: $admin,
            );
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated DB failure on sale_payments', $e->getMessage());
        }

        $this->assertSame(Order::STATUS_CONFIRMED, $orderRb->fresh()->status);
        $this->assertSame(10, $rbProd->fresh()->sellable_stock);
        $this->assertSame(3, $rbProd->fresh()->reserved_stock);
        $this->assertSame(0, Sale::query()->where('order_id', $orderRb->id)->count());
    }
}
