<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Kontrak `last_order_at` + `days_since_last_order` pada payload
 * pelanggan (daftar, detail, dan respons admin terkait).
 *
 * Semantik mengikuti auto-nonaktif customer: patokannya penjualan
 * final terakhir (MAX(sales.finalized_at)) customer tersebut di
 * tokonya sendiri. Draft/confirmed/batal tidak terhitung, penjualan
 * toko lain tidak terhitung, hari dihitung kalender Asia/Jakarta
 * (order hari ini = 0), dan belum pernah order = null/null.
 */
class CustomerLastOrderTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $actorA;

    private string $tokenA;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // "Sekarang" tetap: 29 Des 2026 pukul 10.00 WIB.
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00', 'Asia/Jakarta'));

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $this->actorA = User::factory()->administrator()->inStore($this->storeA)->create();
        $this->tokenA = $this->actorA->createToken('admin-device')->plainTextToken;
    }

    private function makeCustomer(Store $store, string $name): Customer
    {
        $customer = new Customer;
        $customer->forceFill([
            'store_id' => $store->id,
            'name' => $name,
            'normalized_name' => Customer::normalizeSearchName($name),
            'is_active' => true,
            'version' => 1,
        ]);
        $customer->save();

        return $customer;
    }

    /**
     * Catat penjualan final. $finalizedAtJakarta adalah jam dinding
     * Asia/Jakarta; yang tersimpan di database adalah instant UTC-nya,
     * sama seperti finalisasi sungguhan.
     */
    private function makeSale(Customer $customer, Store $store, string $finalizedAtJakarta): void
    {
        $this->sequence++;
        $finalizedAtUtc = CarbonImmutable::parse($finalizedAtJakarta, 'Asia/Jakarta')
            ->setTimezone('UTC')
            ->format('Y-m-d H:i:s');

        $orderId = DB::table('orders')->insertGetId([
            'store_id' => $store->id,
            'order_number' => "ORD-LAST-{$this->sequence}",
            'status' => 'finalized',
            'owner_id' => $this->actorA->id,
            'customer_id' => $customer->id,
            'customer_type' => 'master',
            'customer_name_snapshot' => $customer->name,
            'total_amount' => '10000.00',
            'version' => 1,
            'finalized_at' => $finalizedAtUtc,
            'finalized_by' => $this->actorA->id,
            'created_at' => $finalizedAtUtc,
            'updated_at' => $finalizedAtUtc,
        ]);

        DB::table('sales')->insert([
            'store_id' => $store->id,
            'sale_number' => "SALE-LAST-{$this->sequence}",
            'order_id' => $orderId,
            'sales_owner_id' => $this->actorA->id,
            'finalized_by' => $this->actorA->id,
            'customer_id' => $customer->id,
            'customer_type' => 'master',
            'customer_name_snapshot' => $customer->name,
            'gross_total' => '10000.00',
            'discount_total' => '0.00',
            'net_total' => '10000.00',
            'cost_total' => '6000.00',
            'gross_profit' => '4000.00',
            'payment_method' => 'cash',
            'transfer_amount' => '0.00',
            'cash_tendered' => '10000.00',
            'cash_applied' => '10000.00',
            'change_amount' => '0.00',
            'paid_at' => $finalizedAtUtc,
            'finalized_at' => $finalizedAtUtc,
            'created_at' => $finalizedAtUtc,
            'updated_at' => $finalizedAtUtc,
        ]);
    }

    private function makeOrder(Customer $customer, string $status, string $atJakarta): void
    {
        $this->sequence++;
        $atUtc = CarbonImmutable::parse($atJakarta, 'Asia/Jakarta')
            ->setTimezone('UTC')
            ->format('Y-m-d H:i:s');

        DB::table('orders')->insert([
            'store_id' => $customer->store_id,
            'order_number' => "ORD-LAST-{$this->sequence}",
            'status' => $status,
            'owner_id' => $this->actorA->id,
            'customer_id' => $customer->id,
            'customer_type' => 'master',
            'customer_name_snapshot' => $customer->name,
            'total_amount' => '10000.00',
            'version' => 1,
            'cancelled_at' => $status === 'cancelled' ? $atUtc : null,
            'created_at' => $atUtc,
            'updated_at' => $atUtc,
        ]);
    }

    public function test_customer_with_final_sales_reports_last_order_in_list_and_detail(): void
    {
        $customer = $this->makeCustomer($this->storeA, 'Toko Berorder');
        $this->makeSale($customer, $this->storeA, '2026-12-01 09:30:00');
        $this->makeSale($customer, $this->storeA, '2026-12-20 09:30:00');
        // Pesanan belum final yang lebih baru tidak boleh menggeser
        // patokan, sama seperti auto-nonaktif.
        $this->makeOrder($customer, 'draft', '2026-12-28 09:30:00');
        $this->makeOrder($customer, 'confirmed', '2026-12-28 10:30:00');
        $this->makeOrder($customer, 'cancelled', '2026-12-28 11:30:00');

        $this->withToken($this->tokenA)
            ->getJson('/api/v1/customers?search=Toko Berorder')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $customer->id)
            ->assertJsonPath('data.items.0.last_order_at', '2026-12-20T09:30:00+07:00')
            ->assertJsonPath('data.items.0.days_since_last_order', 9);

        $this->withToken($this->tokenA)
            ->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.last_order_at', '2026-12-20T09:30:00+07:00')
            ->assertJsonPath('data.customer.days_since_last_order', 9);
    }

    public function test_customer_never_ordered_reports_nulls(): void
    {
        $never = $this->makeCustomer($this->storeA, 'Toko Belum Pernah');
        $draftOnly = $this->makeCustomer($this->storeA, 'Toko Draft Saja');
        $this->makeOrder($draftOnly, 'draft', '2026-12-29 08:00:00');
        $this->makeOrder($draftOnly, 'confirmed', '2026-12-29 08:30:00');

        foreach ([$never, $draftOnly] as $customer) {
            $this->withToken($this->tokenA)
                ->getJson("/api/v1/customers/{$customer->id}")
                ->assertOk()
                ->assertJsonPath('data.customer.last_order_at', null)
                ->assertJsonPath('data.customer.days_since_last_order', null);
        }

        $items = collect($this->withToken($this->tokenA)
            ->getJson('/api/v1/customers?per_page=100')
            ->assertOk()
            ->json('data.items'))
            ->keyBy('id');

        $this->assertNull($items[$never->id]['last_order_at']);
        $this->assertNull($items[$never->id]['days_since_last_order']);
        $this->assertNull($items[$draftOnly->id]['last_order_at']);
        $this->assertNull($items[$draftOnly->id]['days_since_last_order']);

        // Respons admin terkait memakai serializer yang sama:
        // pelanggan baru langsung null/null, bukan field hilang.
        $this->withToken($this->tokenA)
            ->postJson('/api/v1/admin/customers', ['name' => 'Toko Baru Sekali'])
            ->assertStatus(201)
            ->assertJsonPath('data.customer.last_order_at', null)
            ->assertJsonPath('data.customer.days_since_last_order', null);
    }

    public function test_order_today_is_zero_days_in_jakarta_calendar(): void
    {
        // 00.30 WIB hari ini masih 17.30 UTC kemarin: tetap "hari ini"
        // menurut kalender Asia/Jakarta.
        $today = $this->makeCustomer($this->storeA, 'Toko Order Hari Ini');
        $this->makeSale($today, $this->storeA, '2026-12-29 00:30:00');

        // 23.30 WIB kemarin baru 10,5 jam lalu, tetapi sudah beda hari
        // kalender Jakarta: 1 hari, bukan 0.
        $yesterday = $this->makeCustomer($this->storeA, 'Toko Order Kemarin');
        $this->makeSale($yesterday, $this->storeA, '2026-12-28 23:30:00');

        $this->withToken($this->tokenA)
            ->getJson("/api/v1/customers/{$today->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.last_order_at', '2026-12-29T00:30:00+07:00')
            ->assertJsonPath('data.customer.days_since_last_order', 0);

        $this->withToken($this->tokenA)
            ->getJson("/api/v1/customers/{$yesterday->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.last_order_at', '2026-12-28T23:30:00+07:00')
            ->assertJsonPath('data.customer.days_since_last_order', 1);
    }

    public function test_last_order_is_isolated_per_store(): void
    {
        // Pelanggan toko A yang penjualan finalnya hanya tercatat di
        // toko B: tidak terhitung, sama seperti auto-nonaktif.
        $customerA = $this->makeCustomer($this->storeA, 'Toko Lintas Toko');
        $this->makeSale($customerA, $this->storeB, '2026-12-29 09:00:00');

        // Pelanggan toko B dengan order di tokonya: tidak terlihat
        // sama sekali dari toko A (daftar maupun tebak ID).
        $customerB = $this->makeCustomer($this->storeB, 'Toko Milik B');
        $this->makeSale($customerB, $this->storeB, '2026-12-29 09:00:00');

        $this->withToken($this->tokenA)
            ->getJson("/api/v1/customers/{$customerA->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.last_order_at', null)
            ->assertJsonPath('data.customer.days_since_last_order', null);

        $listIds = collect($this->withToken($this->tokenA)
            ->getJson('/api/v1/customers?per_page=100')
            ->assertOk()
            ->json('data.items'))
            ->pluck('id')
            ->all();

        $this->assertContains($customerA->id, $listIds);
        $this->assertNotContains($customerB->id, $listIds);

        $this->withToken($this->tokenA)
            ->getJson("/api/v1/customers/{$customerB->id}")
            ->assertStatus(404);
    }
}
