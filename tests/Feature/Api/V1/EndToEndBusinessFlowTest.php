<?php

namespace Tests\Feature\Api\V1;

use App\Models\Product;
use App\Models\StockHold;
use App\Models\StockReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class EndToEndBusinessFlowTest extends TestCase
{
    use RefreshDatabase;

    private function authAs(User $user): self
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $token = $user->createToken('e2e-'.uniqid())->plainTextToken;

        return $this->withToken($token);
    }

    public function test_full_end_to_end_business_flow_and_reconciliation_invariants(): void
    {
        $businessDay = CarbonImmutable::now('Asia/Jakarta')->format('Y-m-d');

        $admin = User::factory()->administrator()->create(['name' => 'Admin E2E']);
        $salesA = User::factory()->sales()->create(['name' => 'Sales A']);
        $salesB = User::factory()->sales()->create(['name' => 'Sales B']);

        // A. Create product with initial stock 20 pcs @ cost 7000
        $createRes = $this->authAs($admin)->postJson('/api/v1/admin/products/unified', [
            'idempotency_key' => 'e2e-prod-create-1',
            'item_code' => 'E2E-TOY-01',
            'name' => 'Mobil E2E',
            'pieces_per_box' => 6,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '60000.00',
            'latest_cost_piece' => '7000.00',
            'is_active' => true,
            'initial_stock' => [
                'input_quantity' => 20,
                'input_unit' => 'pcs',
            ],
        ])->assertCreated();

        $productId = (int) $createRes->json('data.product.id');
        $productVersion = (int) $createRes->json('data.product.version');
        $this->assertSame(20, (int) $createRes->json('data.product.sellable_stock'));

        // B. Restock 2 box (12 pcs) -> sellable 32 pcs
        $this->authAs($admin)->postJson('/api/v1/admin/inventory/restock', [
            'idempotency_key' => 'e2e-restock-1',
            'notes' => 'Restock E2E',
            'items' => [[
                'product_id' => $productId,
                'input_quantity' => 2,
                'input_unit' => 'box',
                'expected_pieces_per_box' => 6,
                'unit_cost_piece' => '7000.00',
                'set_as_latest_cost' => false,
            ]],
        ])->assertCreated();

        $product = Product::query()->findOrFail($productId);
        $this->assertSame(32, $product->sellable_stock);

        // C. Sales A hold & confirm 1 box (6 pcs) -> reserved 6, sellable stays 32
        $draftA = $this->authAs($salesA)->postJson('/api/v1/orders', [
            'idempotency_key' => 'e2e-draft-a',
            'customer_name' => 'Customer A',
        ])->assertCreated();
        $orderAId = (int) $draftA->json('data.order.id');

        $holdA = $this->authAs($salesA)->putJson("/api/v1/orders/{$orderAId}/hold-line", [
            'idempotency_key' => 'e2e-hold-a',
            'version' => (int) $draftA->json('data.order.version'),
            'product_id' => $productId,
            'input_quantity' => 1,
            'input_unit' => 'box',
        ])->assertOk();

        $confirmA = $this->authAs($salesA)->postJson("/api/v1/orders/{$orderAId}/confirm", [
            'idempotency_key' => 'e2e-confirm-a',
            'version' => (int) $holdA->json('data.order.version'),
        ])->assertOk();
        $orderAItemId = (int) $confirmA->json('data.order.items.0.id');

        $product->refresh();
        $this->assertSame(32, $product->sellable_stock);
        $this->assertSame(6, $product->reserved_stock);

        // D. Finalize A: gross 60000, discount 6000, net 54000, transfer 20000, cash_tendered 40000 (applied 34000, change 6000)
        $previewA = $this->authAs($admin)->postJson("/api/v1/admin/orders/{$orderAId}/finalize-preview", [
            'discounts' => [['order_item_id' => $orderAItemId, 'discount_amount' => '6000.00']],
        ])->assertOk()
            ->assertJsonPath('data.preview.totals.net_total', '54000.00')
            ->assertJsonPath('data.preview.totals.cost_total', '42000.00')
            ->assertJsonPath('data.preview.totals.gross_profit', '12000.00');

        $finA = $this->authAs($admin)->postJson("/api/v1/admin/orders/{$orderAId}/finalize", [
            'idempotency_key' => 'e2e-fin-a',
            'expected_version' => (int) $confirmA->json('data.order.version'),
            'preview_fingerprint' => (string) $previewA->json('data.preview.preview_fingerprint'),
            'discounts' => [['order_item_id' => $orderAItemId, 'discount_amount' => '6000.00']],
            'payment' => [
                'transfer_amount' => '20000.00',
                'cash_tendered' => '40000.00',
            ],
        ])->assertCreated()
            ->assertJsonPath('data.sale.payment.cash_applied', '34000.00')
            ->assertJsonPath('data.sale.payment.change_amount', '6000.00');

        $saleAId = (int) $finA->json('data.sale.id');
        $saleAItemId = (int) $finA->json('data.sale.items.0.id');

        // E. Update latest cost to 8000.00
        $product->refresh();
        $this->authAs($admin)->patchJson("/api/v1/admin/products/{$productId}/cost", [
            'version' => $product->version,
            'latest_cost_piece' => '8000.00',
            'reason' => 'Kenaikan modal supplier',
        ])->assertOk();

        // F. Sales B sells 4 pcs: net 40000, cash_tendered 50000 (change 10000), COGS 32000, profit 8000
        $draftB = $this->authAs($salesB)->postJson('/api/v1/orders', [
            'idempotency_key' => 'e2e-draft-b',
            'customer_name' => 'Customer B',
            'items' => [['product_id' => $productId, 'input_quantity' => 4, 'input_unit' => 'pcs']],
        ])->assertCreated();
        $orderBId = (int) $draftB->json('data.order.id');

        $confirmB = $this->authAs($salesB)->postJson("/api/v1/orders/{$orderBId}/confirm", [
            'idempotency_key' => 'e2e-confirm-b',
            'version' => (int) $draftB->json('data.order.version'),
        ])->assertOk();

        $previewB = $this->authAs($admin)->postJson("/api/v1/admin/orders/{$orderBId}/finalize-preview", [
            'discounts' => [],
        ])->assertOk()
            ->assertJsonPath('data.preview.totals.net_total', '40000.00')
            ->assertJsonPath('data.preview.totals.cost_total', '32000.00')
            ->assertJsonPath('data.preview.totals.gross_profit', '8000.00');

        $this->authAs($admin)->postJson("/api/v1/admin/orders/{$orderBId}/finalize", [
            'idempotency_key' => 'e2e-fin-b',
            'expected_version' => (int) $confirmB->json('data.order.version'),
            'preview_fingerprint' => (string) $previewB->json('data.preview.preview_fingerprint'),
            'discounts' => [],
            'payment' => [
                'transfer_amount' => '0.00',
                'cash_tendered' => '50000.00',
            ],
        ])->assertCreated()
            ->assertJsonPath('data.sale.payment.cash_applied', '40000.00')
            ->assertJsonPath('data.sale.payment.change_amount', '10000.00');

        // G. Return 2 pcs from Sale A -> refund_due 18000, COGS reversal 14000
        $retPreview = $this->authAs($admin)->postJson("/api/v1/admin/sales/{$saleAId}/returns/preview", [
            'items' => [['sale_item_id' => $saleAItemId, 'return_pieces' => 2]],
        ])->assertOk()
            ->assertJsonPath('data.preview.totals.refund_due', '18000.00')
            ->assertJsonPath('data.preview.totals.cost_reversal_total', '14000.00');

        $ret = $this->authAs($admin)->postJson("/api/v1/admin/sales/{$saleAId}/returns", [
            'idempotency_key' => 'e2e-rtn-1',
            'preview_fingerprint' => (string) $retPreview->json('data.preview.preview_fingerprint'),
            'reason' => 'Retur sebagian 2 pcs',
            'items' => [['sale_item_id' => $saleAItemId, 'return_pieces' => 2]],
        ])->assertCreated();

        $returnId = (int) $ret->json('data.sales_return.id');
        $returnItemId = (int) $ret->json('data.sales_return.items.0.id');

        // H. Refund cash 8000 + transfer 10000
        $this->authAs($admin)->postJson("/api/v1/admin/returns/{$returnId}/refund", [
            'idempotency_key' => 'e2e-rfd-1',
            'expected_version' => 1,
            'cash_amount' => '8000.00',
            'transfer_amount' => '10000.00',
            'transfer_reference' => 'E2E-TRF-RFD',
        ])->assertOk()
            ->assertJsonPath('data.sales_return.refund_status', 'settled');

        // I. Inspect return: 1 sellable, 1 unsellable
        $this->authAs($admin)->postJson("/api/v1/admin/returns/{$returnId}/inspect", [
            'idempotency_key' => 'e2e-insp-1',
            'expected_version' => 2,
            'notes' => '1 layak, 1 rusak',
            'items' => [[
                'sales_return_item_id' => $returnItemId,
                'sellable_pieces' => 1,
                'unsellable_pieces' => 1,
            ]],
        ])->assertOk()
            ->assertJsonPath('data.sales_return.inspection_status', 'completed')
            ->assertJsonPath('data.sales_return.overall_status', 'completed');

        // Read Invoice A to verify zero mutation
        $this->authAs($admin)->getJson("/api/v1/admin/sales/{$saleAId}/invoice")
            ->assertOk()
            ->assertJsonPath('data.totals.net_total', '54000.00');

        // Checklist kedua pesanan dilengkapi admin utama: stok baru
        // berkurang sekarang (retur sellable menjadi offset).
        foreach ([$orderAId, $orderBId] as $checklistOrderId) {
            $detail = $this->authAs($admin)
                ->getJson("/api/v1/checklists/{$checklistOrderId}")->assertOk();
            foreach ($detail->json('data.checklist_detail.groups.0.items') as $item) {
                $this->authAs($admin)->patchJson(
                    "/api/v1/checklists/{$checklistOrderId}/items/{$item['id']}",
                    ['is_checked' => true],
                )->assertOk();
            }
            $this->authAs($admin)->postJson("/api/v1/checklists/{$checklistOrderId}/complete")
                ->assertOk();
        }

        // Assert exact final inventory state
        $product->refresh();
        $this->assertSame(23, $product->sellable_stock);
        $this->assertSame(1, $product->unsellable_stock);
        $this->assertSame(0, (int) $product->return_pending_inspection_stock);
        $this->assertSame(0, StockHold::query()->active()->count());
        $this->assertSame(0, StockReservation::query()->where('status', StockReservation::STATUS_ACTIVE)->count());

        // Assert exact period report summary
        $this->authAs($admin)
            ->getJson("/api/v1/admin/reports/summary?date_from={$businessDay}&date_to={$businessDay}")
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sale_count', 2)
            ->assertJsonPath('data.profit_summary.return_document_count', 1)
            ->assertJsonPath('data.profit_summary.pcs_sold', 10)
            ->assertJsonPath('data.profit_summary.pcs_returned', 2)
            ->assertJsonPath('data.profit_summary.gross_sales_before_discount', '100000.00')
            ->assertJsonPath('data.profit_summary.sales_discount', '6000.00')
            ->assertJsonPath('data.profit_summary.net_sales', '76000.00')
            ->assertJsonPath('data.profit_summary.net_cogs', '60000.00')
            ->assertJsonPath('data.profit_summary.gross_profit', '16000.00')
            ->assertJsonPath('data.payment_and_refund_movements.net_cash_movement', '66000.00')
            ->assertJsonPath('data.payment_and_refund_movements.net_transfer_movement', '10000.00');

        // Read-only reconciliation invariant command MUST exit 0
        $exitCode = Artisan::call('app:audit-inventory-invariants');
        $this->assertSame(0, $exitCode, Artisan::output());
    }
}
