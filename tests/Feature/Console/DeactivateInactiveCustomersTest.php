<?php

namespace Tests\Feature\Console;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

class DeactivateInactiveCustomersTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $actor;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-20 00:15:00', 'UTC'));

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $this->actor = User::factory()->administrator()->inStore($this->storeA)->create();
    }

    private function makeCustomer(Store $store, Carbon $createdAt, bool $isActive = true): Customer
    {
        $this->sequence++;

        $customer = new Customer;
        $customer->forceFill([
            'store_id' => $store->id,
            'name' => "Customer Uji {$this->sequence}",
            'normalized_name' => "customer uji {$this->sequence}",
            'is_active' => $isActive,
            'version' => 1,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
        $customer->save();

        return $customer;
    }

    private function makeSale(Customer $customer, Store $store, Carbon $finalizedAt): void
    {
        $this->sequence++;
        $orderId = DB::table('orders')->insertGetId([
            'store_id' => $store->id,
            'order_number' => "ORD-UJI-{$this->sequence}",
            'status' => 'finalized',
            'owner_id' => $this->actor->id,
            'customer_id' => $customer->id,
            'customer_type' => 'master',
            'customer_name_snapshot' => $customer->name,
            'total_amount' => '10000.00',
            'version' => 1,
            'finalized_at' => $finalizedAt,
            'finalized_by' => $this->actor->id,
            'created_at' => $finalizedAt,
            'updated_at' => $finalizedAt,
        ]);

        DB::table('sales')->insert([
            'store_id' => $store->id,
            'sale_number' => "SALE-UJI-{$this->sequence}",
            'order_id' => $orderId,
            'sales_owner_id' => $this->actor->id,
            'finalized_by' => $this->actor->id,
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
            'paid_at' => $finalizedAt,
            'finalized_at' => $finalizedAt,
            'created_at' => $finalizedAt,
            'updated_at' => $finalizedAt,
        ]);
    }

    private function makeOrder(Customer $customer, string $status, Carbon $at): void
    {
        $this->sequence++;
        DB::table('orders')->insert([
            'store_id' => $customer->store_id,
            'order_number' => "ORD-UJI-{$this->sequence}",
            'status' => $status,
            'owner_id' => $this->actor->id,
            'customer_id' => $customer->id,
            'customer_type' => 'master',
            'customer_name_snapshot' => $customer->name,
            'total_amount' => '10000.00',
            'version' => 1,
            'cancelled_at' => $status === 'cancelled' ? $at : null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    public function test_customer_with_many_old_transactions_is_deactivated_based_on_last_transaction(): void
    {
        // Dulu sangat sering beli, tetapi transaksi TERAKHIR sudah
        // lebih dari 15 hari lalu: tetap nonaktif. Patokannya
        // transaksi terakhir, bukan jumlah riwayat.
        $loyal = $this->makeCustomer($this->storeA, now()->subDays(180));
        foreach ([120, 90, 60, 45, 30, 16] as $daysAgo) {
            $this->makeSale($loyal, $this->storeA, now()->subDays($daysAgo));
        }

        $this->artisan('app:deactivate-inactive-customers')
            ->expectsOutput('Deactivated 1 inactive customers.')
            ->assertSuccessful();

        $loyal->refresh();
        $this->assertFalse($loyal->is_active);
        $this->assertSame(2, (int) $loyal->version);

        $audit = AuditLog::withoutGlobalScopes()
            ->where('action', 'customer.auto_deactivated')
            ->where('entity_id', $loyal->id)
            ->firstOrFail();
        $this->assertNull($audit->actor_id);
        $this->assertSame((int) $this->storeA->id, (int) $audit->store_id);
        $this->assertSame('no_transaction_for_over_15_days', $audit->changes['reason']);
    }

    public function test_fifteen_day_boundary_and_recent_transaction_stays_active(): void
    {
        $exactlyFifteen = $this->makeCustomer($this->storeA, now()->subDays(60));
        $this->makeSale($exactlyFifteen, $this->storeA, now()->subDays(15));

        $justOver = $this->makeCustomer($this->storeA, now()->subDays(60));
        $this->makeSale($justOver, $this->storeA, now()->subDays(15)->subHour());

        $recent = $this->makeCustomer($this->storeA, now()->subDays(60));
        $this->makeSale($recent, $this->storeA, now()->subDays(14));

        $this->artisan('app:deactivate-inactive-customers')->assertSuccessful();

        $this->assertTrue($exactlyFifteen->fresh()->is_active);
        $this->assertFalse($justOver->fresh()->is_active);
        $this->assertTrue($recent->fresh()->is_active);
    }

    public function test_never_purchased_customer_uses_created_at(): void
    {
        $new = $this->makeCustomer($this->storeA, now()->subDays(14));
        $exactlyFifteen = $this->makeCustomer($this->storeA, now()->subDays(15));
        $old = $this->makeCustomer($this->storeA, now()->subDays(16));

        $this->artisan('app:deactivate-inactive-customers')->assertSuccessful();

        $this->assertTrue($new->fresh()->is_active);
        $this->assertTrue($exactlyFifteen->fresh()->is_active);
        $this->assertFalse($old->fresh()->is_active);

        $audit = AuditLog::withoutGlobalScopes()
            ->where('action', 'customer.auto_deactivated')
            ->where('entity_id', $old->id)
            ->firstOrFail();
        $this->assertSame('never_purchased_for_over_15_days', $audit->changes['reason']);
    }

    public function test_cancelled_or_unfinalized_orders_do_not_count_and_store_isolation(): void
    {
        // Penjualan final terakhir 20 hari lalu; pesanan batal dan
        // pesanan terkonfirmasi kemarin tidak dihitung transaksi.
        $cancelledOnly = $this->makeCustomer($this->storeA, now()->subDays(60));
        $this->makeSale($cancelledOnly, $this->storeA, now()->subDays(20));
        $this->makeOrder($cancelledOnly, 'cancelled', now()->subDay());
        $this->makeOrder($cancelledOnly, 'confirmed', now()->subDay());

        // Penjualan baru-baru ini di toko LAIN tidak menahan
        // penonaktifan customer toko A.
        $otherStoreSale = $this->makeCustomer($this->storeA, now()->subDays(60));
        $this->makeSale($otherStoreSale, $this->storeA, now()->subDays(20));
        $this->makeSale($otherStoreSale, $this->storeB, now()->subDay());

        // Customer toko B dengan penjualan sendiri yang baru tetap aktif.
        $storeBRecent = $this->makeCustomer($this->storeB, now()->subDays(60));
        $this->makeSale($storeBRecent, $this->storeB, now()->subDay());

        // Sudah nonaktif: tidak diubah, version tidak naik, tanpa audit baru.
        $alreadyInactive = $this->makeCustomer($this->storeA, now()->subDays(90), isActive: false);

        $this->artisan('app:deactivate-inactive-customers')
            ->expectsOutput('Deactivated 2 inactive customers.')
            ->assertSuccessful();

        $this->assertFalse($cancelledOnly->fresh()->is_active);
        $this->assertFalse($otherStoreSale->fresh()->is_active);
        $this->assertTrue($storeBRecent->fresh()->is_active);

        $alreadyInactive->refresh();
        $this->assertFalse($alreadyInactive->is_active);
        $this->assertSame(1, (int) $alreadyInactive->version);
        $this->assertSame(0, AuditLog::withoutGlobalScopes()
            ->where('action', 'customer.auto_deactivated')
            ->where('entity_id', $alreadyInactive->id)
            ->count());
    }

    public function test_command_is_scheduled_daily(): void
    {
        $events = collect(Schedule::events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'app:deactivate-inactive-customers'));

        $this->assertCount(1, $events);
        $this->assertSame('15 0 * * *', $events->first()->expression);
        $this->assertSame('Asia/Jakarta', $events->first()->timezone);
    }
}
