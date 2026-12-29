<?php

namespace Tests\Feature\Api\V1;

use App\Events\NotificationCreated;
use App\Models\AppNotification;
use App\Models\Store;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Support\BusinessDateFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Kontrak timezone ujung-ke-ujung (bug jam notifikasi +7 jam):
 * instant tersimpan UTC, sesi MySQL dipin +00:00, payload notifikasi
 * eksplisit Asia/Jakarta (+07:00), dan filter tanggal daftar memakai
 * tanggal bisnis Asia/Jakarta tanpa bergantung zona sesi database.
 */
class TimezoneContractTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
        $this->adminToken = $this->admin->createToken('tz')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_mysql_session_timezone_is_pinned_to_utc(): void
    {
        // Laravel MySqlConnector menjalankan SET time_zone dari kunci ini
        // untuk setiap koneksi, jadi TIMESTAMP tidak lagi dikonversi
        // menurut timezone server MySQL (mis. Asia/Jakarta).
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));
        $this->assertSame('+00:00', config('database.connections.mariadb.timezone'));
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_notification_created_1336_wib_serializes_jakarta_offset_in_list_and_broadcast(): void
    {
        Event::fake([NotificationCreated::class]);

        // 13.36 WIB = 06.36 UTC.
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 6, 36, 0, 'UTC'));

        $notification = app(AppNotificationService::class)->notifyUser(
            $this->admin,
            'stock.low',
            'Stok menipis',
            'Isi uji timezone',
            'product',
            7,
            '/admin/barang/7',
            'tz:1',
        );
        $this->assertNotNull($notification);

        // Broadcast memakai payload yang sama persis.
        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $event): bool {
            $payload = $event->broadcastWith();

            return $payload['created_at'] === '2026-12-29T13:36:00+07:00'
                && $payload['read_at'] === null;
        });

        // Daftar dari database (bukan model in-memory) juga +07:00.
        $this->withToken($this->adminToken)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.items.0.created_at', '2026-12-29T13:36:00+07:00')
            ->assertJsonPath('data.items.0.read_at', null);

        // read_at dibaca pukul 14.05 WIB = 07.05 UTC.
        Carbon::setTestNow(Carbon::create(2026, 12, 29, 7, 5, 0, 'UTC'));
        $this->withToken($this->adminToken)
            ->postJson("/api/v1/notifications/{$notification->id}/read")
            ->assertOk()
            ->assertJsonPath('data.notification.created_at', '2026-12-29T13:36:00+07:00')
            ->assertJsonPath('data.notification.read_at', '2026-12-29T14:05:00+07:00');
    }

    public function test_business_date_filter_uses_jakarta_calendar_date(): void
    {
        // Baris tersimpan sebagai instant UTC:
        // - 2026-12-28 17:30 UTC = 2026-12-29 00:30 WIB (dini hari)
        // - 2026-12-29 06:36 UTC = 2026-12-29 13:36 WIB
        // - 2026-12-29 17:30 UTC = 2026-12-30 00:30 WIB (dini hari besok)
        foreach (['2026-12-28 17:30:00', '2026-12-29 06:36:00', '2026-12-29 17:30:00'] as $i => $createdAt) {
            DB::table('app_notifications')->insert([
                'store_id' => $this->store->id,
                'user_id' => $this->admin->id,
                'type' => 'tz.filter',
                'title' => 'Uji filter '.$i,
                'body' => 'Isi',
                'dedupe_key' => 'tz-filter:'.$i,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $on29th = BusinessDateFilter::apply(
            AppNotification::withoutGlobalScopes()->orderBy('id'),
            'created_at',
            '2026-12-29',
            '2026-12-29',
        )->pluck('dedupe_key')->all();
        $this->assertSame(['tz-filter:0', 'tz-filter:1'], $on29th);

        $from30th = BusinessDateFilter::apply(
            AppNotification::withoutGlobalScopes()->orderBy('id'),
            'created_at',
            '2026-12-30',
            null,
        )->pluck('dedupe_key')->all();
        $this->assertSame(['tz-filter:2'], $from30th);

        $until28th = BusinessDateFilter::apply(
            AppNotification::withoutGlobalScopes()->orderBy('id'),
            'created_at',
            null,
            '2026-12-28',
        )->pluck('dedupe_key')->all();
        $this->assertSame([], $until28th);
    }
}
