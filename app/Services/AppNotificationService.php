<?php

namespace App\Services;

use App\Events\NotificationCreated;
use App\Models\AppNotification;
use App\Models\OrderItemStockAllocation;
use App\Models\StockLocation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pembuatan notifikasi dalam aplikasi + broadcast realtime.
 *
 * Aturan umum:
 * - Penerima harus aktif dan satu toko dengan store_id notifikasi.
 * - `dedupe_key` membuat pemicu yang ter-retry (idempotency replay,
 *   klik ganda) tidak menggandakan notifikasi per penerima; broadcast
 *   hanya dikirim untuk baris yang benar-benar baru.
 * - Broadcast dijadwalkan setelah commit transaksi pemicu
 *   (DB::afterCommit) dan kegagalan transport tidak menggagalkan
 *   transaksi yang sudah commit.
 * - Pelaku tidak dinotifikasi atas tindakannya sendiri, kecuali
 *   pemanggil memang meminta (mis. hasil import untuk pelaku).
 */
class AppNotificationService
{
    /**
     * Ambang stok sellable (pcs) untuk peringatan stok menipis:
     * stok dianggap menipis bila di bawah 12 pcs (<= 11). Notifikasi
     * hanya pada transisi melewati ambang ini (12 -> 11 memicu,
     * 11 -> 10 tidak; naik lagi ke >= 12 lalu turun lagi memicu lagi).
     */
    public const LOW_STOCK_THRESHOLD = 11;

    /**
     * Notifikasi untuk satu pengguna. Mengembalikan baris notifikasi
     * (baru atau yang sudah ada karena dedupe), atau null bila
     * penerima tidak layak (tidak ada/nonaktif/beda toko).
     */
    public function notifyUser(
        User|int $recipient,
        string $type,
        string $title,
        string $body,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $targetPath = null,
        ?string $dedupeKey = null,
        ?int $storeId = null,
    ): ?AppNotification {
        $user = $recipient instanceof User
            ? $recipient
            : User::query()->find($recipient);

        if ($user === null || ! $user->is_active || $user->store_id === null) {
            return null;
        }

        $storeId ??= (int) $user->store_id;
        if ((int) $user->store_id !== $storeId) {
            return null;
        }

        $attributes = [
            'store_id' => $storeId,
            'user_id' => (int) $user->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_path' => $targetPath,
            'dedupe_key' => $dedupeKey,
        ];

        // withoutGlobalScopes: penerima bisa saja bukan pengguna yang
        // sedang login (mis. sales pemilik), scope toko aktor tidak
        // boleh menyembunyikan/mengalihkan baris penerima.
        $notification = $dedupeKey !== null
            ? AppNotification::withoutGlobalScopes()->firstOrCreate(
                ['user_id' => (int) $user->id, 'dedupe_key' => $dedupeKey],
                $attributes,
            )
            : AppNotification::withoutGlobalScopes()->create($attributes);

        if ($notification->wasRecentlyCreated) {
            $this->broadcastAfterCommit($notification);
        }

        return $notification;
    }

    /**
     * Notifikasi untuk semua administrator aktif satu toko, kecuali
     * pelaku ($exceptUserId).
     *
     * @return Collection<int, AppNotification>
     */
    public function notifyAdmins(
        int $storeId,
        ?int $exceptUserId,
        string $type,
        string $title,
        string $body,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $targetPath = null,
        ?string $dedupeKey = null,
    ): Collection {
        return $this->notifyRole(
            User::ROLE_ADMINISTRATOR, $storeId, $exceptUserId, $type, $title, $body,
            $targetType, $targetId, $targetPath, $dedupeKey,
        );
    }

    /**
     * Notifikasi untuk semua pengguna gudang aktif satu toko, kecuali
     * pelaku ($exceptUserId).
     *
     * @return Collection<int, AppNotification>
     */
    public function notifyWarehouseUsers(
        int $storeId,
        ?int $exceptUserId,
        string $type,
        string $title,
        string $body,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $targetPath = null,
        ?string $dedupeKey = null,
    ): Collection {
        return $this->notifyRole(
            User::ROLE_WAREHOUSE, $storeId, $exceptUserId, $type, $title, $body,
            $targetType, $targetId, $targetPath, $dedupeKey,
        );
    }

    /**
     * Notifikasi checklist ke gudang lokasi ambil terkait saja:
     * role warehouse bila lokasi store kebagian alokasi, admin_gudang
     * yang terikat gudang luar yang kebagian alokasi. Lokasi diambil
     * dari alokasi aktif/consumed pesanan bila $locationIds null.
     *
     * @param  list<int>|null  $locationIds
     * @return Collection<int, AppNotification>
     */
    public function notifyWarehouseLocationUsers(
        int $storeId,
        ?int $exceptUserId,
        string $type,
        string $title,
        string $body,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $targetPath = null,
        ?string $dedupeKey = null,
        ?array $locationIds = null,
        ?int $orderId = null,
    ): Collection {
        if ($locationIds === null && $orderId !== null) {
            $locationIds = OrderItemStockAllocation::withoutGlobalScopes()
                ->where('order_id', $orderId)
                ->whereIn('status', [
                    OrderItemStockAllocation::STATUS_RESERVED,
                    OrderItemStockAllocation::STATUS_CONSUMED,
                ])
                ->distinct()
                ->pluck('stock_location_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        $storeLocationIds = StockLocation::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('type', StockLocation::TYPE_STORE)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $includeStoreWarehouse = $locationIds === null
            || array_intersect($locationIds, $storeLocationIds) !== [];
        $externalLocationIds = $locationIds === null
            ? StockLocation::withoutGlobalScopes()
                ->where('store_id', $storeId)
                ->where('type', StockLocation::TYPE_EXTERNAL)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all()
            : array_values(array_diff($locationIds, $storeLocationIds));

        // Penerima berdasarkan akses, bukan role utama: akun
        // multi-akses sales+warehouse tetap menerima notifikasi
        // gudang store, sales+admin_gudang menerima notifikasi
        // gudang luarnya. withAccess mencakup fallback role legacy.
        $recipients = User::query()
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->where(function ($query) use ($includeStoreWarehouse, $externalLocationIds): void {
                if ($includeStoreWarehouse) {
                    $query->orWhere(fn ($q) => $q->withAccess(User::ROLE_WAREHOUSE));
                }
                if ($externalLocationIds !== []) {
                    $query->orWhere(function ($q) use ($externalLocationIds): void {
                        $q->withAccess(User::ROLE_ADMIN_GUDANG)
                            ->whereIn('stock_location_id', $externalLocationIds);
                    });
                }
            })
            ->when($exceptUserId !== null, fn ($query) => $query->where('id', '!=', $exceptUserId))
            ->orderBy('id')
            ->get();

        return $recipients
            ->map(fn (User $recipient): ?AppNotification => $this->notifyUser(
                $recipient, $type, $title, $body, $targetType, $targetId, $targetPath, $dedupeKey, $storeId,
            ))
            ->filter()
            ->values();
    }

    /**
     * @return Collection<int, AppNotification>
     */
    private function notifyRole(
        string $role,
        int $storeId,
        ?int $exceptUserId,
        string $type,
        string $title,
        string $body,
        ?string $targetType,
        ?int $targetId,
        ?string $targetPath,
        ?string $dedupeKey,
    ): Collection {
        $recipients = User::query()
            ->where('store_id', $storeId)
            ->when(
                in_array($role, User::EMPLOYEE_ACCESSES, true),
                fn ($query) => $query->withAccess($role),
                fn ($query) => $query->where('role', $role),
            )
            ->where('is_active', true)
            ->when($exceptUserId !== null, fn ($query) => $query->where('id', '!=', $exceptUserId))
            ->orderBy('id')
            ->get();

        return $recipients
            ->map(fn (User $recipient): ?AppNotification => $this->notifyUser(
                $recipient, $type, $title, $body, $targetType, $targetId, $targetPath, $dedupeKey, $storeId,
            ))
            ->filter()
            ->values();
    }

    /**
     * Notifikasi untuk sales pemilik transaksi/pesanan, kecuali bila
     * ia sendiri pelakunya.
     */
    public function notifySalesOwner(
        ?int $salesOwnerId,
        ?int $exceptUserId,
        string $type,
        string $title,
        string $body,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $targetPath = null,
        ?string $dedupeKey = null,
        ?int $storeId = null,
    ): ?AppNotification {
        if ($salesOwnerId === null || $salesOwnerId === $exceptUserId) {
            return null;
        }

        return $this->notifyUser(
            $salesOwnerId, $type, $title, $body, $targetType, $targetId, $targetPath, $dedupeKey, $storeId,
        );
    }

    public function unreadCountFor(int $userId): int
    {
        return AppNotification::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * Format rupiah ringkas untuk isi notifikasi, mis. Rp1.250.000.
     */
    public static function rupiah(string|int|float $amount): string
    {
        return 'Rp'.number_format((float) $amount, 0, ',', '.');
    }

    private function broadcastAfterCommit(AppNotification $notification): void
    {
        $userId = (int) $notification->user_id;
        $payload = $notification->toApiArray();

        DB::afterCommit(function () use ($userId, $payload): void {
            try {
                event(new NotificationCreated(
                    userId: $userId,
                    notification: $payload,
                    unreadCount: $this->unreadCountFor($userId),
                ));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
