<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseTransferRequest;
use Illuminate\Support\Facades\DB;

/**
 * Permintaan pindah stok gudang luar -> store oleh admin_gudang,
 * ditinjau admin utama.
 *
 * - Pengajuan: gudang asal ditentukan server dari ikatan
 *   admin_gudang (bukan dari body), tujuan selalu lokasi store toko
 *   yang sama. Qty tidak boleh melebihi stok TERSEDIA gudang asal
 *   (fisik - reservasi - hold) saat diajukan. Stok belum bergerak.
 * - Persetujuan admin utama: stok tersedia asal dicek ulang di
 *   dalam transaksi yang sama (stok bisa berubah selagi menunggu),
 *   lalu stok digerakkan atomik lewat StockTransferService yang
 *   sama dengan transfer langsung dua arah admin utama: gudang luar
 *   berkurang, store bertambah, total agregat tetap, tercatat
 *   stock_transfers + pasangan stock_movements. Bila stok tersedia
 *   tidak lagi cukup, persetujuan gagal 422 dan permintaan tetap
 *   pending (bisa disetujui lagi nanti atau ditolak).
 * - Penolakan admin utama: stok tidak bergerak; tercatat sebagai
 *   event riwayat warehouse_transfer_rejected (delta 0) + audit.
 * - Permintaan yang sudah approved/rejected tidak bisa ditinjau
 *   lagi (422), termasuk approve sesudah reject dan sebaliknya.
 * - Isolasi: semua query terikat store aktor; admin_gudang hanya
 *   gudang luar tugasnya, barang/gudang toko lain tidak terlihat.
 */
class WarehouseTransferRequestService
{
    public function __construct(
        private readonly StockLocationService $stockLocations,
        private readonly StockTransferService $transfers,
        private readonly AppNotificationService $notifications,
    ) {}

    /**
     * Admin_gudang mengajukan pindah stok gudang luarnya ke store.
     *
     * @return array<string, mixed>
     */
    public function create(User $actor, int $productId, int $quantityPieces, ?string $reason): array
    {
        $reason = $this->normalizeReason($reason);

        return DB::transaction(function () use ($actor, $productId, $quantityPieces, $reason): array {
            $fromLocation = $this->boundWarehouse($actor);
            if ($fromLocation === null) {
                return $this->error(
                    'ADMIN_GUDANG_LOCATION_REQUIRED',
                    'Akun admin gudang belum terikat gudang luar aktif. Hubungi admin utama toko.',
                    403,
                );
            }

            $product = Product::query()->lockForUpdate()->find($productId);
            if ($product === null) {
                return $this->error('NOT_FOUND', 'Barang tidak ditemukan.', 404);
            }
            if (! $product->is_active) {
                return $this->error('PRODUCT_INACTIVE', 'Barang nonaktif tidak bisa diajukan pindah stok.', 422);
            }

            $toLocation = $this->stockLocations->ensureStoreLocation((int) $actor->store_id);

            $availability = $this->availabilityAt($product, $fromLocation);
            if ($quantityPieces > $availability['available_pieces']) {
                return $this->insufficient($product, $fromLocation, $toLocation, $availability, $quantityPieces);
            }

            $request = WarehouseTransferRequest::withoutGlobalScopes()->create([
                'store_id' => (int) $actor->store_id,
                'product_id' => (int) $product->id,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'from_stock_location_id' => (int) $fromLocation->id,
                'to_stock_location_id' => (int) $toLocation->id,
                'quantity_pieces' => $quantityPieces,
                'reason' => $reason,
                'status' => WarehouseTransferRequest::STATUS_PENDING,
                'requested_by' => (int) $actor->id,
            ]);

            AuditLog::query()->create([
                'store_id' => (int) $actor->store_id,
                'actor_id' => (int) $actor->id,
                'target_type' => 'warehouse_transfer_request',
                'entity_id' => (int) $request->id,
                'action' => 'warehouse_transfer_request.created',
                'changes' => [
                    'product_id' => (int) $product->id,
                    'item_code_snapshot' => $product->item_code,
                    'from_stock_location_id' => (int) $fromLocation->id,
                    'to_stock_location_id' => (int) $toLocation->id,
                    'quantity_pieces' => $quantityPieces,
                    'reason' => $reason,
                ],
            ]);

            $this->notifications->notifyAdmins(
                storeId: (int) $actor->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_transfer_request.created',
                title: 'Permintaan pindah stok gudang luar',
                body: "{$actor->name} mengajukan pindah {$quantityPieces} pcs {$product->name} ({$product->item_code}) "
                    ."dari {$fromLocation->label()} ke {$toLocation->label()}."
                    .($reason !== null ? " Alasan: {$reason}" : '')
                    .' Stok belum bergerak sebelum disetujui.',
                targetType: 'warehouse_transfer_request',
                targetId: (int) $request->id,
                targetPath: '/warehouse-transfer-requests',
                dedupeKey: 'warehouse_transfer_request:'.$request->id.':created',
            );

            $request->load(['product', 'fromStockLocation', 'toStockLocation', 'requester', 'reviewer']);

            return ['request' => $request];
        }, 3);
    }

    /**
     * Admin utama menyetujui: stok bergerak atomik gudang luar ->
     * store, total tetap. Gagal stok tersedia = tetap pending.
     *
     * @return array<string, mixed>
     */
    public function approve(User $actor, int $requestId, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        return DB::transaction(function () use ($actor, $requestId, $ipAddress, $userAgent): array {
            $request = $this->lockRequest($actor, $requestId);
            if ($request === null) {
                return $this->error('NOT_FOUND', 'Permintaan pindah stok tidak ditemukan.', 404);
            }
            if (! $request->isPending()) {
                return $this->notPending($request);
            }

            $product = $request->product_id !== null
                ? Product::query()->lockForUpdate()->find((int) $request->product_id)
                : null;
            if ($product === null) {
                return $this->error(
                    'PRODUCT_NOT_AVAILABLE',
                    'Barang permintaan ini sudah tidak ada sehingga tidak bisa disetujui; tolak permintaan ini.',
                    422,
                );
            }
            if (! $product->is_active) {
                return $this->error('PRODUCT_INACTIVE', 'Barang nonaktif tidak bisa ditransfer.', 422);
            }

            $fromLocation = StockLocation::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->where('type', StockLocation::TYPE_EXTERNAL)
                ->where('is_active', true)
                ->lockForUpdate()
                ->find((int) $request->from_stock_location_id);
            $toLocation = StockLocation::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->where('type', StockLocation::TYPE_STORE)
                ->lockForUpdate()
                ->find((int) $request->to_stock_location_id);
            if ($fromLocation === null || $toLocation === null) {
                return $this->error(
                    'STOCK_LOCATION_INVALID',
                    'Gudang luar asal tidak ditemukan, bukan milik toko ini, atau sedang nonaktif.',
                    422,
                    [
                        'from_stock_location_id' => (int) $request->from_stock_location_id,
                        'to_stock_location_id' => (int) $request->to_stock_location_id,
                    ],
                );
            }

            // Cek ulang stok tersedia asal saat menyetujui: stok
            // bisa sudah berkurang/tereservasi selagi pending.
            $quantityPieces = (int) $request->quantity_pieces;
            $availability = $this->availabilityAt($product, $fromLocation);
            if ($quantityPieces > $availability['available_pieces']) {
                return $this->insufficient($product, $fromLocation, $toLocation, $availability, $quantityPieces);
            }

            $requester = User::query()->find((int) $request->requested_by);
            $reason = $request->reason !== null && trim((string) $request->reason) !== ''
                ? trim((string) $request->reason)
                : 'Permintaan pindah stok gudang luar disetujui admin utama';

            $transfer = $this->transfers->recordTransfer(
                product: $product,
                fromLocation: $fromLocation,
                toLocation: $toLocation,
                quantityPieces: $quantityPieces,
                reason: $reason,
                actor: $actor,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );

            $request->forceFill([
                'status' => WarehouseTransferRequest::STATUS_APPROVED,
                'reviewed_by' => (int) $actor->id,
                'reviewed_at' => now(),
                'stock_transfer_id' => (int) $transfer->id,
            ])->save();

            AuditLog::query()->create([
                'store_id' => (int) $actor->store_id,
                'actor_id' => (int) $actor->id,
                'target_type' => 'warehouse_transfer_request',
                'entity_id' => (int) $request->id,
                'action' => 'warehouse_transfer_request.approved',
                'changes' => [
                    'product_id' => (int) $product->id,
                    'item_code_snapshot' => $product->item_code,
                    'requested_by' => (int) $request->requested_by,
                    'from_stock_location_id' => (int) $fromLocation->id,
                    'to_stock_location_id' => (int) $toLocation->id,
                    'quantity_pieces' => $quantityPieces,
                    'from_balance_before' => (int) $transfer->from_balance_before,
                    'from_balance_after' => (int) $transfer->from_balance_after,
                    'to_balance_before' => (int) $transfer->to_balance_before,
                    'to_balance_after' => (int) $transfer->to_balance_after,
                    'stock_transfer_id' => (int) $transfer->id,
                    'reason' => $request->reason,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            if ($requester !== null) {
                $this->notifications->notifyUser(
                    recipient: $requester,
                    type: 'warehouse_transfer_request.approved',
                    title: 'Permintaan pindah stok disetujui',
                    body: "{$actor->name} menyetujui permintaan {$requester->name} memindahkan {$quantityPieces} pcs "
                        ."{$product->name} ({$product->item_code}) dari {$fromLocation->label()} ke {$toLocation->label()}. "
                        ."Sisa {$fromLocation->label()}: {$transfer->from_balance_after} pcs; "
                        ."sisa {$toLocation->label()}: {$transfer->to_balance_after} pcs.",
                    targetType: 'warehouse_transfer_request',
                    targetId: (int) $request->id,
                    targetPath: '/warehouse-transfer-requests',
                    dedupeKey: 'warehouse_transfer_request:'.$request->id.':approved',
                    storeId: (int) $actor->store_id,
                );
            }

            $request->load(['product', 'fromStockLocation', 'toStockLocation', 'requester', 'reviewer']);

            return ['request' => $request];
        }, 3);
    }

    /**
     * Admin utama menolak: stok tidak bergerak, tercatat riwayat
     * event delta 0 + audit + notifikasi ke pengaju.
     *
     * @return array<string, mixed>
     */
    public function reject(User $actor, int $requestId, ?string $reason, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        $reason = $this->normalizeReason($reason);

        return DB::transaction(function () use ($actor, $requestId, $reason, $ipAddress, $userAgent): array {
            $request = $this->lockRequest($actor, $requestId);
            if ($request === null) {
                return $this->error('NOT_FOUND', 'Permintaan pindah stok tidak ditemukan.', 404);
            }
            if (! $request->isPending()) {
                return $this->notPending($request);
            }

            $request->forceFill([
                'status' => WarehouseTransferRequest::STATUS_REJECTED,
                'reviewed_by' => (int) $actor->id,
                'reviewed_at' => now(),
                'review_reason' => $reason,
            ])->save();

            $fromLocation = StockLocation::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->find((int) $request->from_stock_location_id);
            $toLocation = StockLocation::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->find((int) $request->to_stock_location_id);
            $product = $request->product_id !== null
                ? Product::query()->lockForUpdate()->find((int) $request->product_id)
                : null;

            // Saldo saat penolakan untuk riwayat: stok tidak
            // bergerak, jadi sebelum = sesudah di kedua lokasi.
            $fromRow = $product !== null
                ? ProductStockLocation::withoutGlobalScopes()
                    ->where('product_id', $product->id)
                    ->where('stock_location_id', $request->from_stock_location_id)
                    ->lockForUpdate()
                    ->first()
                : null;
            $toRow = $product !== null
                ? ProductStockLocation::withoutGlobalScopes()
                    ->where('product_id', $product->id)
                    ->where('stock_location_id', $request->to_stock_location_id)
                    ->lockForUpdate()
                    ->first()
                : null;
            $fromQty = (int) ($fromRow?->quantity_pieces ?? 0);
            $toQty = (int) ($toRow?->quantity_pieces ?? 0);
            $aggregate = $product !== null ? (int) $product->sellable_stock : 0;

            StockMovement::withoutGlobalScopes()->create([
                'store_id' => (int) $actor->store_id,
                'product_id' => $request->product_id !== null ? (int) $request->product_id : null,
                'stock_location_id' => (int) $request->from_stock_location_id,
                'from_stock_location_id' => (int) $request->from_stock_location_id,
                'to_stock_location_id' => (int) $request->to_stock_location_id,
                'location_balance_before' => $fromQty,
                'location_balance_after' => $fromQty,
                'reserved_before' => (int) ($fromRow?->reserved_pieces ?? 0),
                'reserved_after' => (int) ($fromRow?->reserved_pieces ?? 0),
                'item_code_snapshot' => $product?->item_code ?? $request->item_code_snapshot,
                'product_name_snapshot' => $product?->name ?? $request->product_name_snapshot,
                'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                'movement_type' => StockMovement::TYPE_WAREHOUSE_TRANSFER_REJECTED,
                'quantity_delta' => 0,
                'balance_before' => $aggregate,
                'balance_after' => $aggregate,
                'reference_type' => 'warehouse_transfer_request',
                'reference_id' => (int) $request->id,
                'actor_id' => (int) $actor->id,
                'notes' => $reason,
            ]);

            AuditLog::query()->create([
                'store_id' => (int) $actor->store_id,
                'actor_id' => (int) $actor->id,
                'target_type' => 'warehouse_transfer_request',
                'entity_id' => (int) $request->id,
                'action' => 'warehouse_transfer_request.rejected',
                'changes' => [
                    'product_id' => $request->product_id !== null ? (int) $request->product_id : null,
                    'item_code_snapshot' => $request->item_code_snapshot,
                    'requested_by' => (int) $request->requested_by,
                    'from_stock_location_id' => (int) $request->from_stock_location_id,
                    'to_stock_location_id' => (int) $request->to_stock_location_id,
                    'quantity_pieces' => (int) $request->quantity_pieces,
                    'from_balance' => $fromQty,
                    'to_balance' => $toQty,
                    'reason' => $request->reason,
                    'review_reason' => $reason,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            $requester = User::query()->find((int) $request->requested_by);
            if ($requester !== null) {
                $productLabel = ($product?->name ?? $request->product_name_snapshot ?? 'barang')
                    .' ('.($product?->item_code ?? $request->item_code_snapshot ?? '-').')';
                $this->notifications->notifyUser(
                    recipient: $requester,
                    type: 'warehouse_transfer_request.rejected',
                    title: 'Permintaan pindah stok ditolak',
                    body: "{$actor->name} menolak permintaan {$requester->name} memindahkan {$request->quantity_pieces} pcs "
                        ."{$productLabel} dari ".($fromLocation?->label() ?? 'gudang luar')
                        .' ke '.($toLocation?->label() ?? 'store')
                        .'. Stok tidak bergerak.'
                        .($reason !== null ? " Alasan penolakan: {$reason}" : ''),
                    targetType: 'warehouse_transfer_request',
                    targetId: (int) $request->id,
                    targetPath: '/warehouse-transfer-requests',
                    dedupeKey: 'warehouse_transfer_request:'.$request->id.':rejected',
                    storeId: (int) $actor->store_id,
                );
            }

            $request->load(['product', 'fromStockLocation', 'toStockLocation', 'requester', 'reviewer']);

            return ['request' => $request];
        }, 3);
    }

    /**
     * Gudang luar aktif tugas admin_gudang ini, atau null bila
     * belum terikat / gudangnya nonaktif / bukan milik tokonya.
     */
    public function boundWarehouse(User $actor): ?StockLocation
    {
        if (! $actor->isAdminGudang() || $actor->stock_location_id === null) {
            return null;
        }

        return StockLocation::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->where('type', StockLocation::TYPE_EXTERNAL)
            ->where('is_active', true)
            ->find((int) $actor->stock_location_id);
    }

    private function lockRequest(User $actor, int $requestId): ?WarehouseTransferRequest
    {
        // Scope global toko aktor: permintaan toko lain = 404.
        return WarehouseTransferRequest::query()
            ->where('store_id', $actor->store_id)
            ->lockForUpdate()
            ->find($requestId);
    }

    /**
     * @return array{quantity_pieces: int, reserved_pieces: int, held_pieces: int, available_pieces: int}
     */
    private function availabilityAt(Product $product, StockLocation $location): array
    {
        $entry = collect($this->stockLocations->availabilityByLocation($product))
            ->firstWhere('location.id', (int) $location->id);

        return [
            'quantity_pieces' => (int) ($entry['quantity_pieces'] ?? 0),
            'reserved_pieces' => (int) ($entry['reserved_pieces'] ?? 0),
            'held_pieces' => (int) ($entry['held_pieces'] ?? 0),
            'available_pieces' => (int) ($entry['available_pieces'] ?? 0),
        ];
    }

    /**
     * @param  array{quantity_pieces: int, reserved_pieces: int, held_pieces: int, available_pieces: int}  $availability
     * @return array<string, mixed>
     */
    private function insufficient(
        Product $product,
        StockLocation $fromLocation,
        StockLocation $toLocation,
        array $availability,
        int $quantityPieces,
    ): array {
        return $this->error(
            'INSUFFICIENT_AVAILABLE_STOCK',
            "Qty permintaan melebihi stok tersedia di {$fromLocation->label()} (fisik dikurangi reservasi dan hold).",
            422,
            [
                'product_id' => (int) $product->id,
                'direction' => 'warehouse_to_store',
                'from_stock_location_id' => (int) $fromLocation->id,
                'to_stock_location_id' => (int) $toLocation->id,
                'physical_pieces' => $availability['quantity_pieces'],
                'reserved_pieces' => $availability['reserved_pieces'],
                'held_pieces' => $availability['held_pieces'],
                'available_pieces' => $availability['available_pieces'],
                'requested_pieces' => $quantityPieces,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function notPending(WarehouseTransferRequest $request): array
    {
        return $this->error(
            'WAREHOUSE_TRANSFER_REQUEST_NOT_PENDING',
            'Permintaan pindah stok ini sudah ditinjau dan tidak bisa ditinjau lagi.',
            422,
            [
                'warehouse_transfer_request_id' => (int) $request->id,
                'status' => $request->status,
            ],
        );
    }

    private function normalizeReason(?string $reason): ?string
    {
        $reason = $reason !== null ? trim($reason) : null;

        return $reason === '' ? null : $reason;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function error(string $code, string $message, int $status, array $details = []): array
    {
        return [
            'error' => [
                'code' => $code,
                'message' => $message,
                'status' => $status,
                'details' => $details,
            ],
        ];
    }
}
