<?php

namespace Tests\Feature\Api\V1;

use App\Events\NotificationCreated;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\AppNotificationService;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $admin1;

    private User $admin2;

    private User $sales;

    private User $adminB;

    private string $admin1Token;

    private string $admin2Token;

    private string $salesToken;

    private string $adminBToken;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);

        $this->admin1 = User::factory()->administrator()->inStore($this->storeA)->create(['name' => 'Admin Satu']);
        $this->admin2 = User::factory()->administrator()->inStore($this->storeA)->create(['name' => 'Admin Dua']);
        $this->sales = User::factory()->sales()->inStore($this->storeA)->create(['name' => 'Sales Satu']);
        $this->adminB = User::factory()->administrator()->inStore($this->storeB)->create(['name' => 'Admin B']);

        $this->admin1Token = $this->admin1->createToken('a1')->plainTextToken;
        $this->admin2Token = $this->admin2->createToken('a2')->plainTextToken;
        $this->salesToken = $this->sales->createToken('s1')->plainTextToken;
        $this->adminBToken = $this->adminB->createToken('ab')->plainTextToken;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function notificationsFor(User $user, ?string $type = null)
    {
        return AppNotification::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->orderBy('id')
            ->get();
    }

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product;
        $product->forceFill(array_merge([
            'store_id' => $this->storeA->id,
            'item_code' => 'KT-NTF-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Mainan Notifikasi',
            'normalized_name' => 'mainan notifikasi',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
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

    private function createDraftOrder(Product $product, int $qty = 2): Order
    {
        $draft = $this->as($this->salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'ntf-draft-'.uniqid(),
                'customer_name' => 'Toko Pelanggan',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => $qty, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertCreated();

        return Order::withoutGlobalScopes()->findOrFail((int) $draft->json('data.order.id'));
    }

    private function finalizeOrder(Order $order): Sale
    {
        $order->refresh();
        $order->load('items');
        $discounts = $order->items->map(fn ($item): array => [
            'order_item_id' => $item->id,
            'discount_amount' => '0.00',
        ])->all();

        $preview = $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize-preview", ['discounts' => $discounts])
            ->assertOk();

        $fin = $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/orders/{$order->id}/finalize", [
                'idempotency_key' => 'ntf-fin-'.uniqid(),
                'expected_version' => (int) $order->version,
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'acknowledge_below_cost' => true,
                'discounts' => $discounts,
                'payment' => [
                    'transfer_amount' => '0.00',
                    'cash_tendered' => (string) $preview->json('data.preview.totals.net_total'),
                ],
            ])
            ->assertCreated();

        return Sale::withoutGlobalScopes()->with('items')->findOrFail((int) $fin->json('data.sale.id'));
    }

    public function test_list_unread_read_read_all_and_isolation(): void
    {
        Event::fake([NotificationCreated::class]);
        $service = app(AppNotificationService::class);

        $first = $service->notifyUser($this->admin1, 'stock.low', 'Stok menipis', 'Isi satu', 'product', 7, '/admin/barang/7', 'uji:1');
        $service->notifyUser($this->admin1, 'order.confirmed_by_sales', 'Pesanan baru', 'Isi dua', 'order', 9, '/admin/pesanan/9', 'uji:2');
        $service->notifyUser($this->sales, 'order.finalized', 'Selesai', 'Isi sales', 'order', 9, '/sales/pesanan/9', 'uji:3');

        // Dedupe: kunci sama tidak menggandakan dan tidak broadcast ulang.
        $again = $service->notifyUser($this->admin1, 'stock.low', 'Stok menipis', 'Isi satu', 'product', 7, '/admin/barang/7', 'uji:1');
        $this->assertSame($first->id, $again->id);
        $this->assertCount(2, $this->notificationsFor($this->admin1));

        // Penerima nonaktif dan beda toko dilewati.
        $inactive = User::factory()->sales()->inStore($this->storeA)->inactive()->create();
        $this->assertNull($service->notifyUser($inactive, 'x.y', 'Judul', 'Isi'));
        $this->assertNull($service->notifyUser($this->adminB, 'x.y', 'Judul', 'Isi', storeId: $this->storeA->id));

        // Broadcast ke channel privat penerima dengan payload kontrak.
        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event): bool {
            $payload = $event->broadcastWith();

            return $event->userId === $this->admin1->id
                && $event->broadcastAs() === 'notification.created'
                && $event->broadcastOn()[0]->name === 'private-user.'.$this->admin1->id.'.notifications'
                && $payload['type'] === 'stock.low'
                && $payload['target_path'] === '/admin/barang/7'
                && $payload['unread_count'] === 1;
        });

        // Daftar hanya milik sendiri + unread_count + pagination.
        $list = $this->as($this->admin1Token)->getJson('/api/v1/notifications?per_page=1')->assertOk();
        $list->assertJsonPath('data.unread_count', 2)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.type', 'order.confirmed_by_sales');

        $this->as($this->salesToken)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonCount(1, 'data.items');

        $this->as($this->adminBToken)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0)
            ->assertJsonCount(0, 'data.items');

        $this->as($this->admin1Token)->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2);

        // Tandai baca milik orang lain/toko lain = 404.
        $salesNotification = $this->notificationsFor($this->sales)->first();
        $this->as($this->admin1Token)->postJson("/api/v1/notifications/{$salesNotification->id}/read")->assertNotFound();
        $this->as($this->adminBToken)->postJson("/api/v1/notifications/{$first->id}/read")->assertNotFound();

        // Tandai baca sendiri (idempotent), lalu unread_only.
        $this->as($this->admin1Token)->postJson("/api/v1/notifications/{$first->id}/read")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.notification.id', $first->id);
        $this->as($this->admin1Token)->postJson("/api/v1/notifications/{$first->id}/read")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);
        $this->as($this->admin1Token)->getJson('/api/v1/notifications?unread_only=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        // Baca semua hanya milik sendiri.
        $this->as($this->admin1Token)->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.unread_count', 0);
        $this->assertSame(1, $service->unreadCountFor($this->sales->id));

        // Tanpa login ditolak.
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
    }

    public function test_notification_channel_auth_only_for_owner(): void
    {
        // Driver null membuat /broadcasting/auth selalu 200 tanpa memeriksa
        // callback channel; ganti ke reverb dummy dan daftarkan ulang channel.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 9,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        $this->app->make(Factory::class)->purge();
        require base_path('routes/channels.php');

        $this->as($this->salesToken)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.'.$this->sales->id.'.notifications',
        ])->assertOk();

        $this->as($this->salesToken)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.'.$this->admin1->id.'.notifications',
        ])->assertForbidden();

        $this->as($this->adminBToken)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.'.$this->admin1->id.'.notifications',
        ])->assertForbidden();
    }

    public function test_sales_confirm_notifies_admins_once_and_admin_cancel_notifies_sales(): void
    {
        $product = $this->createProduct();
        $order = $this->createDraftOrder($product);

        $confirmPayload = ['idempotency_key' => 'ntf-confirm-1', 'version' => (int) $order->version];
        $confirmed = $this->as($this->salesToken)
            ->postJson("/api/v1/orders/{$order->id}/confirm", $confirmPayload)
            ->assertOk();

        foreach ([$this->admin1, $this->admin2] as $admin) {
            $items = $this->notificationsFor($admin, 'order.confirmed_by_sales');
            $this->assertCount(1, $items);
            $this->assertSame("/admin/pesanan/{$order->id}", $items->first()->target_path);
            $this->assertStringContainsString('siap difinalisasi', $items->first()->title);
            $this->assertStringContainsString('Sales Satu', $items->first()->body);
        }
        $this->assertCount(0, $this->notificationsFor($this->sales));
        $this->assertCount(0, $this->notificationsFor($this->adminB));

        // Replay idempotency tidak menggandakan notifikasi.
        $this->as($this->salesToken)
            ->postJson("/api/v1/orders/{$order->id}/confirm", $confirmPayload)
            ->assertOk();
        $this->assertCount(1, $this->notificationsFor($this->admin1, 'order.confirmed_by_sales'));

        // Admin membatalkan -> sales pemilik diberi tahu, admin tidak.
        $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/orders/{$order->id}/cancel", [
                'idempotency_key' => 'ntf-cancel-1',
                'version' => (int) $confirmed->json('data.order.version'),
                'reason' => 'Pelanggan batal',
            ])
            ->assertOk();

        $cancelled = $this->notificationsFor($this->sales, 'order.cancelled_by_admin');
        $this->assertCount(1, $cancelled);
        $this->assertSame("/sales/pesanan/{$order->id}", $cancelled->first()->target_path);
        $this->assertStringContainsString('Pelanggan batal', $cancelled->first()->body);
        $this->assertCount(0, $this->notificationsFor($this->admin1, 'order.cancelled_by_admin'));
        $this->assertCount(0, $this->notificationsFor($this->admin2, 'order.cancelled_by_admin'));
    }

    public function test_admin_confirm_and_revise_notify_sales_owner(): void
    {
        $product = $this->createProduct();
        $order = $this->createDraftOrder($product, 2);

        $confirmed = $this->as($this->admin1Token)
            ->postJson("/api/v1/orders/{$order->id}/confirm", [
                'idempotency_key' => 'ntf-admin-confirm-1',
                'version' => (int) $order->version,
            ])
            ->assertOk();

        $items = $this->notificationsFor($this->sales, 'order.confirmed_by_admin');
        $this->assertCount(1, $items);
        $this->assertSame("/sales/pesanan/{$order->id}", $items->first()->target_path);
        // Admin lain menerima notifikasi checklist lokasi store,
        // bukan notifikasi konfirmasi untuk sales.
        $this->assertCount(0, $this->notificationsFor($this->admin2, 'order.confirmed_by_admin'));
        $this->assertGreaterThanOrEqual(1, $this->notificationsFor($this->admin2)->count());

        $this->as($this->admin1Token)
            ->patchJson("/api/v1/admin/orders/{$order->id}", [
                'idempotency_key' => 'ntf-admin-revise-1',
                'version' => (int) $confirmed->json('data.order.version'),
                'reason' => 'Jumlah dikurangi pelanggan',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertOk();

        $revised = $this->notificationsFor($this->sales, 'order.revised_by_admin');
        $this->assertCount(1, $revised);
        $this->assertStringContainsString('Jumlah dikurangi pelanggan', $revised->first()->body);
    }

    public function test_finalize_notifies_sales_and_stock_threshold_transitions_only(): void
    {
        // Ambang menipis: stok < 12 pcs. Transisi 14 -> 12 belum
        // menipis, jadi belum ada peringatan.
        $lowProduct = $this->createProduct(['item_code' => 'KT-NTF-LOW', 'sellable_stock' => 14]);
        $sell = function (int $qty, string $key) use ($lowProduct): void {
            $order = $this->createDraftOrder($lowProduct, $qty);
            $this->as($this->salesToken)->postJson("/api/v1/orders/{$order->id}/confirm", [
                'idempotency_key' => $key,
                'version' => (int) $order->version,
            ])->assertOk();
            $this->finalizeOrder($order);
            // Stok berkurang & peringatan ambang dipicu checklist lengkap.
            $detail = $this->as($this->admin1Token)
                ->getJson("/api/v1/checklists/{$order->id}")->assertOk();
            foreach ($detail->json('data.checklist_detail.groups.0.items') as $item) {
                $this->as($this->admin1Token)->patchJson(
                    "/api/v1/checklists/{$order->id}/items/{$item['id']}",
                    ['is_checked' => true],
                )->assertOk();
            }
            $this->as($this->admin1Token)
                ->postJson("/api/v1/checklists/{$order->id}/complete")->assertOk();
        };

        $sell(2, 'ntf-low-confirm-12');
        $this->assertCount(0, $this->notificationsFor($this->admin1, 'stock.low'));
        $this->assertCount(1, $this->notificationsFor($this->sales, 'order.finalized'));

        // 12 -> 11 melewati ambang: admin toko ini diperingatkan.
        $sell(1, 'ntf-low-confirm-11');
        foreach ([$this->admin1, $this->admin2] as $admin) {
            $low = $this->notificationsFor($admin, 'stock.low');
            $this->assertCount(1, $low);
            $this->assertSame("/admin/barang/{$lowProduct->id}", $low->first()->target_path);
            $this->assertStringContainsString('tersisa 11 pcs', $low->first()->body);
        }
        $this->assertCount(0, $this->notificationsFor($this->sales, 'stock.low'));
        $this->assertCount(0, $this->notificationsFor($this->adminB, 'stock.low'));

        // Penjualan berikutnya saat stok sudah rendah (11 -> 10):
        // tanpa peringatan baru (anti-spam transisi).
        $sell(1, 'ntf-low-confirm-10');
        $this->assertCount(1, $this->notificationsFor($this->admin1, 'stock.low'));

        // Stok naik lagi ke >= 12 (restock) lalu turun lagi ke 11:
        // peringatan baru boleh muncul.
        $lowProduct->forceFill(['sellable_stock' => 13])->save();
        $sell(1, 'ntf-low-confirm-12b');
        $this->assertCount(1, $this->notificationsFor($this->admin1, 'stock.low'));
        $sell(1, 'ntf-low-confirm-11b');
        $this->assertCount(2, $this->notificationsFor($this->admin1, 'stock.low'));

        // Stok habis tetap di 0: 3 -> jual 3 -> 0.
        $emptyProduct = $this->createProduct(['item_code' => 'KT-NTF-EMPTY', 'sellable_stock' => 3]);
        $order3 = $this->createDraftOrder($emptyProduct, 3);
        $this->as($this->salesToken)->postJson("/api/v1/orders/{$order3->id}/confirm", [
            'idempotency_key' => 'ntf-empty-confirm',
            'version' => (int) $order3->version,
        ])->assertOk();
        $this->finalizeOrder($order3);
        $detail3 = $this->as($this->admin1Token)
            ->getJson("/api/v1/checklists/{$order3->id}")->assertOk();
        foreach ($detail3->json('data.checklist_detail.groups.0.items') as $item) {
            $this->as($this->admin1Token)->patchJson(
                "/api/v1/checklists/{$order3->id}/items/{$item['id']}",
                ['is_checked' => true],
            )->assertOk();
        }
        $this->as($this->admin1Token)
            ->postJson("/api/v1/checklists/{$order3->id}/complete")->assertOk();

        $empty = $this->notificationsFor($this->admin1, 'stock.empty');
        $this->assertCount(1, $empty);
        $this->assertStringContainsString('habis', $empty->first()->body);
    }

    public function test_return_created_refunded_and_inspected_notifications(): void
    {
        $product = $this->createProduct(['sellable_stock' => 20]);
        $order = $this->createDraftOrder($product, 2);
        $this->as($this->salesToken)->postJson("/api/v1/orders/{$order->id}/confirm", [
            'idempotency_key' => 'ntf-rtn-confirm',
            'version' => (int) $order->version,
        ])->assertOk();
        $sale = $this->finalizeOrder($order);
        $saleItem = $sale->items->first();

        $preview = $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 1]],
            ])
            ->assertOk();

        $ret = $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/sales/{$sale->id}/returns", [
                'idempotency_key' => 'ntf-rtn-create',
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'reason' => 'Barang rusak',
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 1]],
            ])
            ->assertCreated();
        $returnId = (int) $ret->json('data.sales_return.id');
        $returnItemId = (int) $ret->json('data.sales_return.items.0.id');

        // Admin lain + sales pemilik; pelaku tidak.
        $adminCreated = $this->notificationsFor($this->admin2, 'return.created');
        $this->assertCount(1, $adminCreated);
        $this->assertSame("/admin/retur/{$returnId}", $adminCreated->first()->target_path);
        $this->assertStringContainsString('menunggu pemeriksaan', $adminCreated->first()->body);
        $this->assertStringContainsString('Pengembalian uang', $adminCreated->first()->body);
        $this->assertCount(0, $this->notificationsFor($this->admin1, 'return.created'));

        $salesCreated = $this->notificationsFor($this->sales, 'return.created');
        $this->assertCount(1, $salesCreated);
        $this->assertSame("/sales/retur/{$returnId}", $salesCreated->first()->target_path);

        // Refund dicatat admin -> sales.
        $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/returns/{$returnId}/refund", [
                'idempotency_key' => 'ntf-rtn-refund',
                'expected_version' => 1,
                'cash_amount' => '10000.00',
                'transfer_amount' => '0.00',
            ])
            ->assertOk();
        $refunded = $this->notificationsFor($this->sales, 'return.refunded');
        $this->assertCount(1, $refunded);
        $this->assertStringContainsString('Rp10.000', $refunded->first()->body);

        // Pemeriksaan selesai -> sales.
        $this->as($this->admin1Token)
            ->postJson("/api/v1/admin/returns/{$returnId}/inspect", [
                'idempotency_key' => 'ntf-rtn-inspect',
                'expected_version' => 2,
                'notes' => 'Kondisi baik',
                'items' => [[
                    'sales_return_item_id' => $returnItemId,
                    'sellable_pieces' => 1,
                    'unsellable_pieces' => 0,
                ]],
            ])
            ->assertOk();
        $inspected = $this->notificationsFor($this->sales, 'return.inspected');
        $this->assertCount(1, $inspected);
        $this->assertStringContainsString('selesai', $inspected->first()->title);
    }

    public function test_import_finished_notification_deduped_and_partial(): void
    {
        $header = 'Kode Barang*;Nama Barang*;Isi per Box*;Harga Jual per Pcs*;Harga Jual per Box;Harga Modal per Pcs;Stok Awal Box;Stok Awal Pcs;Status Aktif';
        $csv = implode("\n", [
            $header,
            'NTF-001;Boneka Notifikasi;12;25.000;;15.000;0;5;Aktif',
        ]);

        $import = fn (string $contents, string $key) => $this->as($this->admin1Token)
            ->post('/api/v1/admin/products/import', [
                'file' => $this->makeCsv($contents),
                'mode' => 'skip_duplicates',
                'idempotency_key' => $key,
            ]);

        $import($csv, 'ntf-import-1')->assertOk()
            ->assertJsonPath('data.idempotent_replay', false);

        // Pelaku dan admin lain sama-sama menerima hasil import.
        foreach ([$this->admin1, $this->admin2] as $admin) {
            $items = $this->notificationsFor($admin, 'import.completed');
            $this->assertCount(1, $items);
            $this->assertSame('/admin/barang/import', $items->first()->target_path);
            $this->assertStringContainsString('1 barang baru', $items->first()->body);
        }
        $this->assertCount(0, $this->notificationsFor($this->sales));

        // Klik ganda / retry key yang sama tidak menggandakan.
        $import($csv, 'ntf-import-1')->assertOk()
            ->assertJsonPath('data.idempotent_replay', true);
        $this->assertCount(1, $this->notificationsFor($this->admin1, 'import.completed'));

        // Ada baris gagal -> import.partial.
        $partialCsv = implode("\n", [
            $header,
            'NTF-002;Boneka Kedua;12;25.000;;15.000;0;5;Aktif',
            'NTF-003;;12;25.000;;15.000;0;5;Aktif',
        ]);
        $import($partialCsv, 'ntf-import-2')->assertOk();
        $partial = $this->notificationsFor($this->admin1, 'import.partial');
        $this->assertCount(1, $partial);
        $this->assertStringContainsString('1 gagal', $partial->first()->body);
    }

    public function test_sales_account_created_deactivated_deleted_notify_other_admins(): void
    {
        $created = $this->as($this->admin1Token)
            ->postJson('/api/v1/admin/sales', [
                'name' => 'Sales Baru',
                'username' => 'sales_baru_ntf',
                'password' => 'SalesStrongPass123!',
            ])
            ->assertCreated();
        $salesId = (int) $created->json('data.user.id');

        $items = $this->notificationsFor($this->admin2, 'sales_account.created');
        $this->assertCount(1, $items);
        $this->assertSame('/admin/pengguna-sales', $items->first()->target_path);
        $this->assertStringContainsString('Sales Baru', $items->first()->body);
        $this->assertCount(0, $this->notificationsFor($this->admin1, 'sales_account.created'));
        $this->assertCount(0, $this->notificationsFor($this->adminB));

        $this->as($this->admin1Token)
            ->patchJson("/api/v1/admin/sales/{$salesId}/status", ['is_active' => false])
            ->assertOk();
        $this->assertCount(1, $this->notificationsFor($this->admin2, 'sales_account.deactivated'));

        // Nonaktifkan lagi saat sudah nonaktif: tanpa notifikasi baru.
        $this->as($this->admin1Token)
            ->patchJson("/api/v1/admin/sales/{$salesId}/status", ['is_active' => false])
            ->assertOk();
        $this->assertCount(1, $this->notificationsFor($this->admin2, 'sales_account.deactivated'));

        $this->as($this->admin1Token)
            ->deleteJson("/api/v1/admin/sales/{$salesId}")
            ->assertOk();
        $deleted = $this->notificationsFor($this->admin2, 'sales_account.deleted');
        $this->assertCount(1, $deleted);
        $this->assertStringContainsString('Sales Baru', $deleted->first()->body);
    }

    private function makeCsv(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kelvin-ntf-').'.csv';
        $this->tempFiles[] = $path;
        file_put_contents($path, $contents);

        return new UploadedFile($path, 'import.csv', 'text/csv', null, true);
    }
}
