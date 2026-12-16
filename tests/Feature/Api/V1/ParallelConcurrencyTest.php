<?php

namespace Tests\Feature\Api\V1;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SalesReturn;
use App\Models\SalesReturnRefund;
use App\Models\StockHold;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\StockReceipt;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\FinalizationService;
use App\Services\OrderService;
use App\Services\ReturnService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ParallelConcurrencyTest extends TestCase
{
    private const ITERATIONS = 3;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Real multi-process concurrency test runs against MySQL only.');
        }

        $dbName = DB::selectOne('SELECT DATABASE() as db')->db ?? null;
        $this->assertSame('kelvin_toys_test', $dbName, 'Safety guard: must run ONLY on kelvin_toys_test.');

        $this->resetTestingDatabase();
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql' && (DB::selectOne('SELECT DATABASE() as db')->db ?? null) === 'kelvin_toys_test') {
            $this->resetTestingDatabase();
        }

        parent::tearDown();
    }

    private function resetTestingDatabase(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([
            'sales_return_inspection_items',
            'sales_return_inspections',
            'sales_return_refunds',
            'sales_return_items',
            'sales_returns',
            'sale_payments',
            'sale_items',
            'sales',
            'stock_holds',
            'stock_reservations',
            'order_items',
            'orders',
            'stock_operations',
            'stock_movements',
            'stock_receipt_items',
            'stock_receipts',
            'product_cost_histories',
            'idempotency_keys',
            'audit_logs',
            'products',
            'customers',
            'personal_access_tokens',
            'users',
        ] as $table) {
            DB::table($table)->truncate();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function createCommittedProduct(int $sellable = 20): Product
    {
        $product = new Product();
        $product->forceFill([
            'item_code' => 'KT-PAR-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Mainan Paralel',
            'normalized_name' => 'mainan paralel',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => $sellable,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'return_pending_inspection_stock' => 0,
            'latest_cost_piece' => '6000.00',
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
        ]);
        $product->save();

        if ($sellable > 0) {
            StockMovement::query()->create([
                'product_id' => $product->id,
                'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                'movement_type' => 'initial_stock',
                'quantity_delta' => $sellable,
                'balance_before' => 0,
                'balance_after' => $sellable,
                'reference_type' => 'manual_fixture',
                'reference_id' => $product->id,
                'actor_id' => User::query()->value('id') ?? 1,
                'notes' => 'Fixture stok awal paralel',
            ]);
        }

        return $product->refresh();
    }

    /**
     * Spawn two independent PHP processes synchronized by a filesystem barrier.
     *
     * @param  array<string, mixed>  $payload1
     * @param  array<string, mixed>  $payload2
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runParallelPair(string $scenario1, array $payload1, string $scenario2, array $payload2): array
    {
        $dir = sys_get_temp_dir().'/kt_par_'.uniqid();
        mkdir($dir, 0777, true);

        $ready1 = $dir.'/ready_1';
        $ready2 = $dir.'/ready_2';
        $goFile = $dir.'/go';
        $worker = base_path('tests/Support/parallel_worker.php');
        $cmd = PHP_BINARY.' '.escapeshellarg($worker);

        $specs = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = array_merge($_ENV, [
            'APP_ENV' => 'testing.mysql',
            'BROADCAST_CONNECTION' => 'null',
        ]);

        $p1 = proc_open($cmd, $specs, $pipes1, base_path(), $env);
        $p2 = proc_open($cmd, $specs, $pipes2, base_path(), $env);

        $this->assertIsResource($p1);
        $this->assertIsResource($p2);

        fwrite($pipes1[0], json_encode([
            'ready_file' => $ready1,
            'go_file' => $goFile,
            'scenario' => $scenario1,
            'payload' => $payload1,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes1[0]);

        fwrite($pipes2[0], json_encode([
            'ready_file' => $ready2,
            'go_file' => $goFile,
            'scenario' => $scenario2,
            'payload' => $payload2,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes2[0]);

        $deadline = microtime(true) + 10.0;
        while (! (file_exists($ready1) && file_exists($ready2))) {
            if (microtime(true) > $deadline) {
                proc_terminate($p1);
                proc_terminate($p2);
                $this->fail('Timeout waiting for parallel worker processes to signal ready.');
            }
            usleep(1000);
        }

        // Release both processes simultaneously
        file_put_contents($goFile, '1');

        $out1 = stream_get_contents($pipes1[1]);
        $err1 = stream_get_contents($pipes1[2]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        $code1 = proc_close($p1);

        $out2 = stream_get_contents($pipes2[1]);
        $err2 = stream_get_contents($pipes2[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        $code2 = proc_close($p2);

        @unlink($ready1);
        @unlink($ready2);
        @unlink($goFile);
        @rmdir($dir);

        $this->assertSame(0, $code1, "Worker 1 failed ({$code1}): {$err1} | {$out1}");
        $this->assertSame(0, $code2, "Worker 2 failed ({$code2}): {$err2} | {$out2}");

        return [
            json_decode((string) $out1, true, 512, JSON_THROW_ON_ERROR),
            json_decode((string) $out2, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    public function test_scenario_a_parallel_hold_for_last_stock_prevents_oversell(): void
    {
        for ($i = 1; $i <= self::ITERATIONS; $i++) {
            $this->resetTestingDatabase();

            $sales1 = User::factory()->sales()->create();
            $sales2 = User::factory()->sales()->create();
            $product = $this->createCommittedProduct(20);

            $orderService = app(OrderService::class);
            $d1 = $orderService->createDraft("a-d1-{$i}", ['customer_name' => 'C1'], $sales1)['order'];
            $d2 = $orderService->createDraft("a-d2-{$i}", ['customer_name' => 'C2'], $sales2)['order'];

            [$r1, $r2] = $this->runParallelPair(
                'hold_line',
                [
                    'actor_id' => $sales1->id,
                    'order_id' => $d1->id,
                    'idempotency_key' => "a-h1-{$i}",
                    'expected_version' => 1,
                    'product_id' => $product->id,
                    'input_quantity' => 15,
                    'input_unit' => 'pcs',
                ],
                'hold_line',
                [
                    'actor_id' => $sales2->id,
                    'order_id' => $d2->id,
                    'idempotency_key' => "a-h2-{$i}",
                    'expected_version' => 1,
                    'product_id' => $product->id,
                    'input_quantity' => 15,
                    'input_unit' => 'pcs',
                ]
            );

            $okCount = (int) $r1['ok'] + (int) $r2['ok'];
            $this->assertSame(1, $okCount, 'Exactly one parallel hold of 15 pcs must succeed.');
            $failed = $r1['ok'] ? $r2 : $r1;
            $this->assertSame('INSUFFICIENT_AVAILABLE_STOCK', $failed['error_code']);

            $product->refresh();
            $this->assertSame(15, (int) StockHold::query()->where('product_id', $product->id)->active()->sum('held_pieces'));
            $this->assertSame(5, $product->availableStock());
            $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));
        }
    }

    public function test_scenario_b_parallel_finalize_same_order_with_different_keys_creates_single_sale(): void
    {
        for ($i = 1; $i <= self::ITERATIONS; $i++) {
            $this->resetTestingDatabase();

            $admin1 = User::factory()->administrator()->create();
            $admin2 = User::factory()->administrator()->create();
            $sales = User::factory()->sales()->create();
            $product = $this->createCommittedProduct(20);

            $orderService = app(OrderService::class);
            $draft = $orderService->createDraft("b-d-{$i}", [
                'customer_name' => 'Cust B',
                'items' => [['product_id' => $product->id, 'input_quantity' => 4, 'input_unit' => 'pcs']],
            ], $sales)['order'];
            $confirmed = $orderService->confirm($draft->id, "b-c-{$i}", 1, $sales)['order'];

            $finService = app(FinalizationService::class);
            $preview = $finService->preview($confirmed->id, [])['preview'];

            [$r1, $r2] = $this->runParallelPair(
                'finalize',
                [
                    'actor_id' => $admin1->id,
                    'order_id' => $confirmed->id,
                    'idempotency_key' => "b-f1-{$i}",
                    'expected_version' => $confirmed->version,
                    'preview_fingerprint' => $preview['preview_fingerprint'],
                    'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '40000.00'],
                ],
                'finalize',
                [
                    'actor_id' => $admin2->id,
                    'order_id' => $confirmed->id,
                    'idempotency_key' => "b-f2-{$i}",
                    'expected_version' => $confirmed->version,
                    'preview_fingerprint' => $preview['preview_fingerprint'],
                    'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '40000.00'],
                ]
            );

            $this->assertSame(1, (int) $r1['ok'] + (int) $r2['ok']);
            $this->assertSame(1, Sale::query()->where('order_id', $confirmed->id)->count());
            $this->assertSame(1, SalePayment::query()->count());
            $this->assertSame(16, $product->fresh()->sellable_stock);
            $this->assertSame(0, $product->fresh()->reserved_stock);
            $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));
        }
    }

    public function test_scenario_c_parallel_identical_restock_with_same_key_applies_once(): void
    {
        for ($i = 1; $i <= self::ITERATIONS; $i++) {
            $this->resetTestingDatabase();

            $admin = User::factory()->administrator()->create();
            $product = $this->createCommittedProduct(10);

            $sharedKey = "c-restock-shared-{$i}";
            $payload = [
                'actor_id' => $admin->id,
                'idempotency_key' => $sharedKey,
                'items' => [[
                    'product_id' => $product->id,
                    'input_quantity' => 5,
                    'input_unit' => 'pcs',
                    'unit_cost_piece' => '6000.00',
                    'set_as_latest_cost' => false,
                ]],
            ];

            [$r1, $r2] = $this->runParallelPair('restock', $payload, 'restock', $payload);

            $this->assertTrue($r1['ok'], 'Worker 1 should succeed or replay cleanly.');
            $this->assertTrue($r2['ok'], 'Worker 2 should succeed or replay cleanly.');
            $this->assertSame(1, (int) $r1['idempotent_replay'] + (int) $r2['idempotent_replay']);
            $this->assertSame($r1['receipt_id'], $r2['receipt_id']);
            $this->assertSame(1, StockReceipt::query()->count());
            $this->assertSame(15, $product->fresh()->sellable_stock);
            $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));
        }
    }

    public function test_scenario_d_parallel_returns_cannot_exceed_sold_qty(): void
    {
        for ($i = 1; $i <= self::ITERATIONS; $i++) {
            $this->resetTestingDatabase();

            $admin1 = User::factory()->administrator()->create();
            $admin2 = User::factory()->administrator()->create();
            $sales = User::factory()->sales()->create();
            $product = $this->createCommittedProduct(20);

            $orderService = app(OrderService::class);
            $draft = $orderService->createDraft("d-d-{$i}", [
                'customer_name' => 'Cust D',
                'items' => [['product_id' => $product->id, 'input_quantity' => 10, 'input_unit' => 'pcs']],
            ], $sales)['order'];
            $confirmed = $orderService->confirm($draft->id, "d-c-{$i}", 1, $sales)['order'];

            $finService = app(FinalizationService::class);
            $previewFin = $finService->preview($confirmed->id, [])['preview'];
            $sale = $finService->finalize(
                $confirmed->id,
                "d-f-{$i}",
                [
                    'expected_version' => $confirmed->version,
                    'preview_fingerprint' => $previewFin['preview_fingerprint'],
                    'discounts' => [],
                    'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '100000.00'],
                ],
                $admin1
            )['sale'];
            $saleItemId = $sale->items->first()->id;

            $retService = app(ReturnService::class);
            $retPreview = $retService->preview($sale->id, [['sale_item_id' => $saleItemId, 'return_pieces' => 7]]);

            [$r1, $r2] = $this->runParallelPair(
                'post_return',
                [
                    'actor_id' => $admin1->id,
                    'sale_id' => $sale->id,
                    'idempotency_key' => "d-r1-{$i}",
                    'preview_fingerprint' => $retPreview['preview_fingerprint'],
                    'items' => [['sale_item_id' => $saleItemId, 'return_pieces' => 7]],
                ],
                'post_return',
                [
                    'actor_id' => $admin2->id,
                    'sale_id' => $sale->id,
                    'idempotency_key' => "d-r2-{$i}",
                    'preview_fingerprint' => $retPreview['preview_fingerprint'],
                    'items' => [['sale_item_id' => $saleItemId, 'return_pieces' => 7]],
                ]
            );

            $this->assertSame(1, (int) $r1['ok'] + (int) $r2['ok']);
            $this->assertSame(1, SalesReturn::query()->where('sale_id', $sale->id)->count());
            $this->assertSame(7, (int) $product->fresh()->return_pending_inspection_stock);
            $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));
        }
    }

    public function test_scenario_e_parallel_refund_settlement_with_different_keys_creates_single_refund(): void
    {
        for ($i = 1; $i <= self::ITERATIONS; $i++) {
            $this->resetTestingDatabase();

            $admin1 = User::factory()->administrator()->create();
            $admin2 = User::factory()->administrator()->create();
            $sales = User::factory()->sales()->create();
            $product = $this->createCommittedProduct(20);

            $orderService = app(OrderService::class);
            $draft = $orderService->createDraft("e-d-{$i}", [
                'customer_name' => 'Cust E',
                'items' => [['product_id' => $product->id, 'input_quantity' => 5, 'input_unit' => 'pcs']],
            ], $sales)['order'];
            $confirmed = $orderService->confirm($draft->id, "e-c-{$i}", 1, $sales)['order'];

            $finService = app(FinalizationService::class);
            $previewFin = $finService->preview($confirmed->id, [])['preview'];
            $sale = $finService->finalize(
                $confirmed->id,
                "e-f-{$i}",
                [
                    'expected_version' => $confirmed->version,
                    'preview_fingerprint' => $previewFin['preview_fingerprint'],
                    'discounts' => [],
                    'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '50000.00'],
                ],
                $admin1
            )['sale'];

            $retService = app(ReturnService::class);
            $retPreview = $retService->preview($sale->id, [['sale_item_id' => $sale->items->first()->id, 'return_pieces' => 2]]);
            $ret = $retService->postReturn(
                $sale->id,
                "e-ret-{$i}",
                $retPreview['preview_fingerprint'],
                'Retur E',
                null,
                [['sale_item_id' => $sale->items->first()->id, 'return_pieces' => 2]],
                $admin1
            )['sales_return'];

            [$r1, $r2] = $this->runParallelPair(
                'record_refund',
                [
                    'actor_id' => $admin1->id,
                    'return_id' => $ret->id,
                    'idempotency_key' => "e-rfd1-{$i}",
                    'expected_version' => 1,
                    'cash_amount' => '20000.00',
                    'transfer_amount' => '0.00',
                ],
                'record_refund',
                [
                    'actor_id' => $admin2->id,
                    'return_id' => $ret->id,
                    'idempotency_key' => "e-rfd2-{$i}",
                    'expected_version' => 1,
                    'cash_amount' => '20000.00',
                    'transfer_amount' => '0.00',
                ]
            );

            $this->assertSame(1, (int) $r1['ok'] + (int) $r2['ok']);
            $failed = $r1['ok'] ? $r2 : $r1;
            $this->assertSame('RETURN_ALREADY_REFUNDED', $failed['error_code']);
            $this->assertSame(1, SalesReturnRefund::query()->where('sales_return_id', $ret->id)->count());
            $this->assertSame('20000.00', (string) $ret->fresh()->refund_paid);
            $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));
        }
    }

    public function test_scenario_f_parallel_hold_vs_mark_unsellable_maintains_available_invariant(): void
    {
        for ($i = 1; $i <= self::ITERATIONS; $i++) {
            $this->resetTestingDatabase();

            $admin = User::factory()->administrator()->create();
            $sales = User::factory()->sales()->create();
            $product = $this->createCommittedProduct(20);

            $orderService = app(OrderService::class);
            $draft = $orderService->createDraft("f-d-{$i}", ['customer_name' => 'Cust F'], $sales)['order'];

            [$r1, $r2] = $this->runParallelPair(
                'hold_line',
                [
                    'actor_id' => $sales->id,
                    'order_id' => $draft->id,
                    'idempotency_key' => "f-h-{$i}",
                    'expected_version' => 1,
                    'product_id' => $product->id,
                    'input_quantity' => 15,
                    'input_unit' => 'pcs',
                ],
                'mark_unsellable',
                [
                    'actor_id' => $admin->id,
                    'idempotency_key' => "f-m-{$i}",
                    'data' => [
                        'product_id' => $product->id,
                        'input_quantity' => 10,
                        'input_unit' => 'pcs',
                        'reason' => 'Rusak paralel',
                    ],
                ]
            );

            $this->assertSame(1, (int) $r1['ok'] + (int) $r2['ok'], 'Only one of hold(15) or mark_unsellable(10) can succeed on sellable=20.');

            $product->refresh();
            $activeHolds = (int) StockHold::query()->where('product_id', $product->id)->active()->sum('held_pieces');
            $this->assertGreaterThanOrEqual(0, $product->availableStock());
            $this->assertGreaterThanOrEqual($activeHolds + (int) $product->reserved_stock, (int) $product->sellable_stock);
            $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));
        }
    }
}
