<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-RPT-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Mainan Laporan',
            'normalized_name' => 'mainan laporan',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 100,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'return_pending_inspection_stock' => 0,
            'latest_cost_piece' => '7000.00',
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
    private function createFinalizedSaleAt(
        User $admin,
        User $sales,
        array $lines,
        CarbonImmutable $finalizedAtUtc,
        array $payment = [],
    ): Sale {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('s-'.uniqid())->plainTextToken;

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'rpt-draft-'.uniqid(),
                'customer_name' => 'Toko Laporan',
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
                'idempotency_key' => 'rpt-conf-'.uniqid(),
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
                'idempotency_key' => 'rpt-fin-'.uniqid(),
                'expected_version' => $confirmedVersion,
                'preview_fingerprint' => $fingerprint,
                'acknowledge_below_cost' => true,
                'discounts' => $discounts,
                'payment' => array_merge([
                    'transfer_amount' => '0.00',
                    'cash_tendered' => $netTotal,
                ], $payment),
            ])
            ->assertCreated();

        $saleId = (int) $fin->json('data.sale.id');
        DB::table('sales')->where('id', $saleId)->update([
            'finalized_at' => $finalizedAtUtc->format('Y-m-d H:i:s'),
            'paid_at' => $finalizedAtUtc->format('Y-m-d H:i:s'),
        ]);

        return Sale::query()->with('items')->findOrFail($saleId);
    }

    private function createReturnAt(
        User $admin,
        Sale $sale,
        array $items,
        CarbonImmutable $postedAtUtc,
    ): SalesReturn {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-rtn-'.uniqid())->plainTextToken;

        $preview = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => $items,
            ])
            ->assertOk();

        $ret = $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", [
                'idempotency_key' => 'rpt-rtn-'.uniqid(),
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'reason' => 'Retur uji laporan',
                'items' => $items,
            ])
            ->assertCreated();

        $returnId = (int) $ret->json('data.sales_return.id');
        DB::table('sales_returns')->where('id', $returnId)->update([
            'posted_at' => $postedAtUtc->format('Y-m-d H:i:s'),
        ]);

        return SalesReturn::query()->findOrFail($returnId);
    }

    public function test_core_profit_metrics_mixed_payment_cost_snapshot_and_cross_month_dates(): void
    {
        $admin = User::factory()->administrator()->create(['name' => 'Admin Rpt']);
        $sales = User::factory()->sales()->create(['name' => 'Sales Rpt']);
        $product = $this->createProduct([
            'selling_price_piece' => '10000.00',
            'latest_cost_piece' => '7000.00',
        ]);

        // Fixture A: 10 pcs on 2026-11-15 10:00 WIB (03:00 UTC), gross 100000, discount 10000, net 90000, cost 70000, profit 20000
        // Mixed payment: transfer 40000, cash_tendered 100000 -> cash_applied 50000, change 50000
        $saleTimeUtc = CarbonImmutable::create(2026, 11, 15, 3, 0, 0, 'UTC');
        $sale = $this->createFinalizedSaleAt(
            $admin,
            $sales,
            [['product' => $product, 'qty' => 10, 'unit' => 'pcs', 'discount' => '10000.00']],
            $saleTimeUtc,
            ['transfer_amount' => '40000.00', 'cash_tendered' => '100000.00']
        );

        // Mutate master cost after finalization -> must NOT alter report COGS
        $product->update(['latest_cost_piece' => '9500.00']);

        // Fixture B: Return 3 pcs posted in SAME month (2026-11-20 WIB) -> return net 27000, COGS reversal 21000
        $returnTimeUtc = CarbonImmutable::create(2026, 11, 20, 4, 0, 0, 'UTC');
        $ret = $this->createReturnAt(
            $admin,
            $sale,
            [['sale_item_id' => $sale->items->first()->id, 'return_pieces' => 3]],
            $returnTimeUtc
        );

        // Fixture E: Refund settled on DIFFERENT date (2026-12-02 WIB)
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-rfd')->plainTextToken;

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$ret->id}/refund", [
                'idempotency_key' => 'rpt-rfd-1',
                'expected_version' => 1,
                'cash_amount' => '17000.00',
                'transfer_amount' => '10000.00',
            ])
            ->assertOk();
        DB::table('sales_return_refunds')->where('sales_return_id', $ret->id)->update([
            'settled_at' => CarbonImmutable::create(2026, 12, 2, 5, 0, 0, 'UTC')->format('Y-m-d H:i:s'),
        ]);

        // November summary: net_sales = 63000, net_cogs = 49000, gross_profit = 14000, cash_refunded = 0 (refund was Dec)
        $novSummary = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/summary?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.profit_summary.gross_sales_before_discount', '100000.00')
            ->assertJsonPath('data.profit_summary.sales_discount', '10000.00')
            ->assertJsonPath('data.profit_summary.sales_after_discount', '90000.00')
            ->assertJsonPath('data.profit_summary.posted_return_value', '27000.00')
            ->assertJsonPath('data.profit_summary.net_sales', '63000.00')
            ->assertJsonPath('data.profit_summary.sales_cogs', '70000.00')
            ->assertJsonPath('data.profit_summary.return_cogs_reversal', '21000.00')
            ->assertJsonPath('data.profit_summary.net_cogs', '49000.00')
            ->assertJsonPath('data.profit_summary.gross_profit', '14000.00')
            ->assertJsonPath('data.profit_summary.gross_margin_percent', '22.22')
            ->assertJsonPath('data.profit_summary.pcs_sold', 10)
            ->assertJsonPath('data.profit_summary.pcs_returned', 3)
            ->assertJsonPath('data.payment_and_refund_movements.cash_received_applied', '50000.00')
            ->assertJsonPath('data.payment_and_refund_movements.transfer_received', '40000.00')
            ->assertJsonPath('data.payment_and_refund_movements.cash_refunded', '0.00')
            ->assertJsonPath('data.payment_and_refund_movements.transfer_refunded', '0.00')
            ->assertJsonPath('data.payment_and_refund_movements.net_cash_movement', '50000.00')
            ->assertJsonPath('data.payment_and_refund_movements.net_transfer_movement', '40000.00');

        $this->assertSame('Asia/Jakarta', $novSummary->json('data.metadata.business_timezone'));

        // December summary: only refund settlement appears in movements; November profit untouched
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/summary?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.profit_summary.net_sales', '0.00')
            ->assertJsonPath('data.profit_summary.gross_margin_percent', null)
            ->assertJsonPath('data.payment_and_refund_movements.cash_refunded', '17000.00')
            ->assertJsonPath('data.payment_and_refund_movements.transfer_refunded', '10000.00')
            ->assertJsonPath('data.payment_and_refund_movements.net_cash_movement', '-17000.00')
            ->assertJsonPath('data.payment_and_refund_movements.net_transfer_movement', '-10000.00');
    }

    public function test_return_only_negative_period_timezone_boundary_and_sales_filter(): void
    {
        $admin = User::factory()->administrator()->create();
        $salesA = User::factory()->sales()->create(['name' => 'Sales A']);
        $salesB = User::factory()->sales()->create(['name' => 'Sales B']);
        $product = $this->createProduct(['selling_price_piece' => '10000.00', 'latest_cost_piece' => '6000.00']);

        // Sale at 2026-10-31 23:30 WIB == 2026-10-31 16:30 UTC (October!)
        $octSale = $this->createFinalizedSaleAt(
            $admin,
            $salesA,
            [['product' => $product, 'qty' => 2, 'unit' => 'pcs']],
            CarbonImmutable::create(2026, 10, 31, 16, 30, 0, 'UTC')
        );

        // Sale for Sales B at 2026-11-01 00:30 WIB == 2026-10-31 17:30 UTC (November in Asia/Jakarta!)
        $this->createFinalizedSaleAt(
            $admin,
            $salesB,
            [['product' => $product, 'qty' => 1, 'unit' => 'pcs']],
            CarbonImmutable::create(2026, 10, 31, 17, 30, 0, 'UTC')
        );

        // Return for Sales A's October sale posted in November (2026-11-05 WIB)
        $this->createReturnAt(
            $admin,
            $octSale,
            [['sale_item_id' => $octSale->items->first()->id, 'return_pieces' => 2]],
            CarbonImmutable::create(2026, 11, 5, 5, 0, 0, 'UTC')
        );

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-tz')->plainTextToken;

        // Filter November for Sales A only: negative net_sales (-20000), margin null
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/reports/summary?date_from=2026-11-01&date_to=2026-11-30&sales_id={$salesA->id}")
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sale_count', 0)
            ->assertJsonPath('data.profit_summary.return_document_count', 1)
            ->assertJsonPath('data.profit_summary.net_sales', '-20000.00')
            ->assertJsonPath('data.profit_summary.net_cogs', '-12000.00')
            ->assertJsonPath('data.profit_summary.gross_profit', '-8000.00')
            ->assertJsonPath('data.profit_summary.gross_margin_percent', null);

        // Trends for November (all sales): 2026-11-01 includes Sales B's 17:30 UTC sale!
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/trends?date_from=2026-11-01&date_to=2026-11-30&grouping=day')
            ->assertOk()
            ->assertJsonPath('data.items.0.period', '2026-11-01')
            ->assertJsonPath('data.items.0.net_sales', '10000.00')
            ->assertJsonPath('data.items.1.period', '2026-11-05')
            ->assertJsonPath('data.items.1.net_sales', '-20000.00');

        // Empty period returns zeros and null margin
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/summary?date_from=2025-01-01&date_to=2025-01-31')
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sale_count', 0)
            ->assertJsonPath('data.profit_summary.net_sales', '0.00')
            ->assertJsonPath('data.profit_summary.gross_margin_percent', null);
    }

    public function test_recycled_item_code_on_different_product_ids_not_merged_and_sales_role_forbidden(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();

        $p1 = $this->createProduct(['item_code' => 'SAME-CODE', 'name' => 'Produk Lama']);
        $p2 = $this->createProduct(['item_code' => 'SAME-CODE-2', 'name' => 'Produk Baru']);
        // Force p2 to have different ID and same item_code_snapshot in a second sale (simulating recycled code)
        $nowUtc = CarbonImmutable::create(2026, 12, 10, 5, 0, 0, 'UTC');

        $this->createFinalizedSaleAt($admin, $sales, [['product' => $p1, 'qty' => 2, 'unit' => 'pcs']], $nowUtc);
        $s2 = $this->createFinalizedSaleAt($admin, $sales, [['product' => $p2, 'qty' => 3, 'unit' => 'pcs']], $nowUtc);
        DB::table('sale_items')->where('sale_id', $s2->id)->update(['item_code_snapshot' => 'SAME-CODE']);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-prod')->plainTextToken;

        $byProduct = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/by-product?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk();

        $this->assertCount(2, $byProduct->json('data.items'));
        $this->assertSame(2, $byProduct->json('data.pagination.total'));

        // By-sales, sales detail, and returns detail endpoints work
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/by-sales?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.items.0.pcs_sold', 5);

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/sales?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/returns?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 0);

        // Sales role MUST be rejected on all report endpoints
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('s-forbid')->plainTextToken;

        foreach (['summary', 'trends', 'by-sales', 'by-product', 'sales', 'returns'] as $ep) {
            $this->withToken($salesToken)
                ->getJson("/api/v1/admin/reports/{$ep}")
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'FORBIDDEN');
        }
    }

    public function test_multiple_cost_snapshots_in_same_period_and_indonesian_validation_messages(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct([
            'selling_price_piece' => '25000.00',
            'latest_cost_piece' => '10000.00',
        ]);

        // Morning sale: 2 pcs @ cost 10000 => 20000
        $morningUtc = CarbonImmutable::create(2026, 12, 12, 2, 0, 0, 'UTC'); // 09:00 WIB
        $morningSale = $this->createFinalizedSaleAt($admin, $sales, [
            ['product' => $product, 'qty' => 2, 'unit' => 'pcs'],
        ], $morningUtc);

        // Update master cost to 15000 before afternoon sale
        $product->forceFill(['latest_cost_piece' => '15000.00'])->save();

        // Afternoon sale: 3 pcs @ cost 15000 => 45000
        $afternoonUtc = CarbonImmutable::create(2026, 12, 12, 8, 0, 0, 'UTC'); // 15:00 WIB
        $afternoonSale = $this->createFinalizedSaleAt($admin, $sales, [
            ['product' => $product, 'qty' => 3, 'unit' => 'pcs'],
        ], $afternoonUtc);

        // Change master cost to 20000 afterwards: must NOT alter report
        $product->forceFill(['latest_cost_piece' => '20000.00'])->save();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-multi-cost')->plainTextToken;

        // Total modal periode = 20000 + 45000 = 65000 (bukan 75000)
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/summary?date_from=2026-12-12&date_to=2026-12-12')
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sales_cogs', '65000.00')
            ->assertJsonPath('data.profit_summary.net_cogs', '65000.00')
            ->assertJsonPath('data.profit_summary.net_sales', '125000.00')
            ->assertJsonPath('data.profit_summary.gross_profit', '60000.00');

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/by-product?date_from=2026-12-12&date_to=2026-12-12')
            ->assertOk()
            ->assertJsonPath('data.items.0.sales_cogs', '65000.00')
            ->assertJsonPath('data.items.0.net_cogs', '65000.00');

        // Sales detail exposes per-item snapshot cost for admin
        $salesDetail = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/sales?date_from=2026-12-12&date_to=2026-12-12&sort_dir=asc')
            ->assertOk();
        $this->assertSame('10000.00', $salesDetail->json('data.items.0.items.0.unit_cost_snapshot'));
        $this->assertSame('20000.00', $salesDetail->json('data.items.0.items.0.line_cost_total'));
        $this->assertSame('15000.00', $salesDetail->json('data.items.1.items.0.unit_cost_snapshot'));
        $this->assertSame('45000.00', $salesDetail->json('data.items.1.items.0.line_cost_total'));

        // Return 1 pc from morning sale reverses 10000.00 (not 15000 or 20000)
        $this->createReturnAt(
            $admin,
            $morningSale,
            [['sale_item_id' => $morningSale->items->first()->id, 'return_pieces' => 1]],
            CarbonImmutable::create(2026, 12, 12, 10, 0, 0, 'UTC')
        );

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/summary?date_from=2026-12-12&date_to=2026-12-12')
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sales_cogs', '65000.00')
            ->assertJsonPath('data.profit_summary.return_cogs_reversal', '10000.00')
            ->assertJsonPath('data.profit_summary.net_cogs', '55000.00');

        // Validation message is simple Indonesian while error.code remains VALIDATION_ERROR
        $badReq = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/trends?grouping=invalid')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.message', 'Data yang dikirim belum valid. Periksa kembali isian Anda.');
        $this->assertStringContainsString('tidak valid', (string) $badReq->json('error.details.grouping.0'));

        // Sales forbidden error does not leak cost/profit
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $salesToken = $sales->createToken('s-msg')->plainTextToken;
        $forbid = $this->withToken($salesToken)
            ->getJson('/api/v1/admin/reports/summary')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonPath('error.message', 'Anda tidak memiliki izin untuk melakukan tindakan ini.');
        $this->assertStringNotContainsString('modal', strtolower((string) $forbid->getContent()));
    }

    public function test_report_transaction_and_return_counts_avoid_double_counting_and_match_contract_paths(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $p1 = $this->createProduct(['selling_price_piece' => '10000.00', 'latest_cost_piece' => '6000.00']);
        $p2 = $this->createProduct(['selling_price_piece' => '12000.00', 'latest_cost_piece' => '7000.00']);

        $saleDateUtc = CarbonImmutable::create(2026, 12, 14, 3, 0, 0, 'UTC'); // 2026-12-14 10:00 WIB

        // Sale 1: 2 items (3 + 4 = 7 pcs), plus extra sale_payments row to verify no join multiplication
        $sale1 = $this->createFinalizedSaleAt($admin, $sales, [
            ['product' => $p1, 'qty' => 3, 'unit' => 'pcs'],
            ['product' => $p2, 'qty' => 4, 'unit' => 'pcs'],
        ], $saleDateUtc);
        DB::table('sale_payments')->insert([
            'store_id' => $sale1->store_id,
            'sale_id' => $sale1->id,
            'payment_method' => 'cash',
            'transfer_amount' => '0.00',
            'cash_tendered' => '1000.00',
            'cash_applied' => '1000.00',
            'change_amount' => '0.00',
            'paid_at' => $saleDateUtc->format('Y-m-d H:i:s'),
            'recorded_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Sale 2: 3 pcs (total = 10 pcs across 2 finalized sales)
        $this->createFinalizedSaleAt($admin, $sales, [
            ['product' => $p1, 'qty' => 3, 'unit' => 'pcs'],
        ], $saleDateUtc);

        // One posted return document with 2 items (1 + 1 = 2 pcs) on 2026-12-15 WIB, plus inspection & refund
        $returnDateUtc = CarbonImmutable::create(2026, 12, 15, 4, 0, 0, 'UTC'); // 2026-12-15 11:00 WIB
        $ret = $this->createReturnAt(
            $admin,
            $sale1,
            [
                ['sale_item_id' => $sale1->items[0]->id, 'return_pieces' => 1],
                ['sale_item_id' => $sale1->items[1]->id, 'return_pieces' => 1],
            ],
            $returnDateUtc
        );

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('a-counts')->plainTextToken;

        $ret->load('items');
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$ret->id}/inspect", [
                'idempotency_key' => 'cnt-insp-1',
                'expected_version' => 1,
                'notes' => 'Cek kondisi',
                'items' => [
                    ['sales_return_item_id' => $ret->items[0]->id, 'sellable_pieces' => 1, 'unsellable_pieces' => 0],
                    ['sales_return_item_id' => $ret->items[1]->id, 'sellable_pieces' => 0, 'unsellable_pieces' => 1],
                ],
            ])
            ->assertOk();

        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/returns/{$ret->id}/refund", [
                'idempotency_key' => 'cnt-rfd-1',
                'expected_version' => 2,
                'cash_amount' => (string) $ret->refund_due,
                'transfer_amount' => '0.00',
            ])
            ->assertOk();

        // Summary: 2 sales, 1 return document, 10 pcs sold, 2 pcs returned
        $summary = $this->withToken($adminToken)
            ->getJson("/api/v1/admin/reports/summary?date_from=2026-12-14&date_to=2026-12-15&sales_id={$sales->id}")
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sale_count', 2)
            ->assertJsonPath('data.profit_summary.return_document_count', 1)
            ->assertJsonPath('data.profit_summary.pcs_sold', 10)
            ->assertJsonPath('data.profit_summary.pcs_returned', 2);

        $this->assertIsInt($summary->json('data.profit_summary.sale_count'));
        $this->assertIsInt($summary->json('data.profit_summary.return_document_count'));

        // Trends: 2026-12-14 has 2 sales & 10 pcs; 2026-12-15 has 1 return & 2 pcs
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/reports/trends?date_from=2026-12-14&date_to=2026-12-15&grouping=day&sales_id={$sales->id}")
            ->assertOk()
            ->assertJsonPath('data.items.0.period', '2026-12-14')
            ->assertJsonPath('data.items.0.sale_count', 2)
            ->assertJsonPath('data.items.0.return_document_count', 0)
            ->assertJsonPath('data.items.0.pcs_sold', 10)
            ->assertJsonPath('data.items.0.pcs_returned', 0)
            ->assertJsonPath('data.items.1.period', '2026-12-15')
            ->assertJsonPath('data.items.1.sale_count', 0)
            ->assertJsonPath('data.items.1.return_document_count', 1)
            ->assertJsonPath('data.items.1.pcs_sold', 0)
            ->assertJsonPath('data.items.1.pcs_returned', 2);

        // Empty period returns integer 0
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/reports/summary?date_from=2025-02-01&date_to=2025-02-28')
            ->assertOk()
            ->assertJsonPath('data.profit_summary.sale_count', 0)
            ->assertJsonPath('data.profit_summary.return_document_count', 0)
            ->assertJsonPath('data.profit_summary.pcs_sold', 0)
            ->assertJsonPath('data.profit_summary.pcs_returned', 0);
    }
}
