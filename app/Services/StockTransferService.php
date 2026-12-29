<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\InventoryBroadcaster;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transfer stok antar lokasi di dalam satu store.
 *
 * Jalur masuknya dua, semantiknya satu — stok gudang luar adalah
 * PINDAHAN dari store, bukan stok baru:
 * - admin utama: transfer eksplisit dua arah store <-> gudang luar
 *   (transfer() + direction store_to_warehouse (default perilaku
 *   lama) / warehouse_to_store, idempoten bila idempotency_key
 *   dikirim);
 * - admin_gudang: tambah/edit naik qty gudang luarnya mengambil
 *   selisih dari store (AdminGudangProductController); edit
 *   turun/hapus baris ber-qty ditolak di sana dan hanya berpindah
 *   ke store lewat pengajuan yang disetujui admin utama
 *   (WarehouseTransferRequestService). Keduanya memakai
 *   recordTransfer() yang sama agar tidak dobel hitung.
 *
 * Atomik dalam satu transaksi: qty fisik asal berkurang dan tujuan
 * bertambah sebesar qty yang sama; total agregat produk tidak
 * berubah. Qty keluar tidak boleh melebihi stok TERSEDIA asal
 * (fisik - reservasi pesanan - hold draft) agar barang yang sudah
 * dibooking tidak ikut berpindah. Tercatat di stock_transfers + dua
 * baris stock_movements (transfer_out/transfer_in, pair_group sama,
 * referensi stock_transfer) + audit log.
 */
class StockTransferService
{
    public function __construct(
        private readonly StockLocationService $stockLocations,
        private readonly AppNotificationService $notifications,
    ) {}

    /**
     * Transfer admin utama antara lokasi store dan satu gudang luar.
     *
     * $toStockLocationId adalah id GUDANG LUAR yang terlibat (field
     * lama dipertahankan apa adanya demi kompatibilitas frontend):
     * direction store_to_warehouse (default bila absen) berarti
     * store -> gudang luar itu, warehouse_to_store berarti gudang
     * luar itu -> store. Arah sebenarnya selalu terbaca dari
     * from/to_stock_location_id + direction di respons.
     *
     * @return array<string, mixed>
     */
    public function transfer(
        int $productId,
        int $toStockLocationId,
        int $quantityPieces,
        string $reason,
        User $actor,
        ?string $idempotencyKey = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        string $direction = StockTransfer::DIRECTION_STORE_TO_WAREHOUSE,
    ): array {
        $reason = trim($reason);
        $payloadHash = hash('sha256', (string) json_encode([
            'product_id' => $productId,
            'to_stock_location_id' => $toStockLocationId,
            'quantity_pieces' => $quantityPieces,
            'reason' => $reason,
            'direction' => $direction,
        ]));
        // Hash payload lama (sebelum direction ada): replay request
        // lama tanpa direction sesudah deploy tetap dikenali sebagai
        // transfer yang sama, bukan konflik. Hanya sah untuk arah
        // default; arah balik tidak boleh cocok dengan hash lama.
        $legacyPayloadHash = hash('sha256', (string) json_encode([
            'product_id' => $productId,
            'to_stock_location_id' => $toStockLocationId,
            'quantity_pieces' => $quantityPieces,
            'reason' => $reason,
        ]));
        $acceptedHashes = $direction === StockTransfer::DIRECTION_STORE_TO_WAREHOUSE
            ? [$payloadHash, $legacyPayloadHash]
            : [$payloadHash];

        try {
            return DB::transaction(function () use (
                $productId,
                $toStockLocationId,
                $quantityPieces,
                $reason,
                $actor,
                $idempotencyKey,
                $payloadHash,
                $acceptedHashes,
                $direction,
                $ipAddress,
                $userAgent,
            ): array {
                if ($idempotencyKey !== null && $idempotencyKey !== '') {
                    $existing = StockTransfer::withoutGlobalScopes()
                        ->where('actor_id', $actor->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null) {
                        if (! in_array($existing->payload_hash, $acceptedHashes, true)) {
                            return $this->error(
                                'IDEMPOTENCY_CONFLICT',
                                'Idempotency key sudah digunakan dengan payload yang berbeda.',
                                409,
                            );
                        }
                        $existing->load(['product', 'fromStockLocation', 'toStockLocation', 'actor']);

                        return ['transfer' => $existing, 'idempotent_replay' => true];
                    }
                }

                $product = Product::query()->lockForUpdate()->find($productId);
                if ($product === null) {
                    return $this->error('NOT_FOUND', 'Barang tidak ditemukan.', 404);
                }
                if (! $product->is_active) {
                    return $this->error('PRODUCT_INACTIVE', 'Barang nonaktif tidak bisa ditransfer.', 422);
                }

                $storeLocation = $this->stockLocations->ensureStoreLocation((int) $actor->store_id);
                $warehouseLocation = StockLocation::withoutGlobalScopes()
                    ->where('store_id', $actor->store_id)
                    ->where('type', StockLocation::TYPE_EXTERNAL)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->find($toStockLocationId);
                if ($warehouseLocation === null) {
                    return $this->error(
                        'STOCK_LOCATION_INVALID',
                        'Gudang luar tidak ditemukan, bukan milik toko ini, atau sedang nonaktif.',
                        422,
                        [
                            'to_stock_location_id' => $toStockLocationId,
                            'direction' => $direction,
                        ],
                    );
                }
                // Arah menentukan asal/tujuan; gudang luar yang sama
                // bisa jadi tujuan (store_to_warehouse) atau asal
                // (warehouse_to_store). Batas qty selalu stok
                // TERSEDIA lokasi asal di bawah.
                [$fromLocation, $toLocation] = $direction === StockTransfer::DIRECTION_WAREHOUSE_TO_STORE
                    ? [$warehouseLocation, $storeLocation]
                    : [$storeLocation, $warehouseLocation];

                $availability = collect($this->stockLocations->availabilityByLocation($product));
                $fromEntry = $availability->firstWhere('location.id', (int) $fromLocation->id);
                $fromPhysical = (int) ($fromEntry['quantity_pieces'] ?? 0);
                $fromReserved = (int) ($fromEntry['reserved_pieces'] ?? 0);
                $fromHeld = (int) ($fromEntry['held_pieces'] ?? 0);
                $fromAvailable = (int) ($fromEntry['available_pieces'] ?? 0);

                if ($quantityPieces > $fromAvailable) {
                    return $this->error(
                        'INSUFFICIENT_AVAILABLE_STOCK',
                        "Qty transfer melebihi stok tersedia di {$fromLocation->label()} (fisik dikurangi reservasi dan hold).",
                        422,
                        [
                            'product_id' => (int) $product->id,
                            'direction' => $direction,
                            'from_stock_location_id' => (int) $fromLocation->id,
                            'to_stock_location_id' => (int) $toLocation->id,
                            'physical_pieces' => $fromPhysical,
                            'reserved_pieces' => $fromReserved,
                            'held_pieces' => $fromHeld,
                            'available_pieces' => $fromAvailable,
                            'requested_pieces' => $quantityPieces,
                        ],
                    );
                }

                $transfer = $this->recordTransfer(
                    product: $product,
                    fromLocation: $fromLocation,
                    toLocation: $toLocation,
                    quantityPieces: $quantityPieces,
                    reason: $reason,
                    actor: $actor,
                    idempotencyKey: $idempotencyKey,
                    payloadHash: $payloadHash,
                    ipAddress: $ipAddress,
                    userAgent: $userAgent,
                );

                // Admin gudang gudang luar yang terlibat diberi tahu
                // dua arah: stok masuk ke gudangnya, atau stok
                // ditarik admin utama dari gudangnya ke store.
                $isPullBack = $direction === StockTransfer::DIRECTION_WAREHOUSE_TO_STORE;
                $this->notifications->notifyChecklistLocationUsers(
                    storeId: (int) $actor->store_id,
                    exceptUserId: (int) $actor->id,
                    type: $isPullBack ? 'stock_transfer.pulled_back' : 'stock_transfer.received',
                    title: $isPullBack
                        ? 'Stok ditarik dari gudang luar ke store'
                        : 'Stok transfer masuk gudang luar',
                    body: "{$actor->name} memindahkan {$quantityPieces} pcs {$product->name} ({$product->item_code}) "
                        ."dari {$fromLocation->label()} ke {$toLocation->label()}. "
                        ."Sisa {$fromLocation->label()}: {$transfer->from_balance_after} pcs; "
                        ."sisa {$toLocation->label()}: {$transfer->to_balance_after} pcs. Alasan: {$reason}",
                    targetType: 'product',
                    targetId: (int) $product->id,
                    targetPath: '/admin-gudang/barang/'.$product->id,
                    dedupeKey: 'stock_transfer:'.$transfer->id.':'.($isPullBack ? 'pulled_back' : 'received'),
                    locationIds: [(int) $warehouseLocation->id],
                );

                $transfer->load(['product', 'fromStockLocation', 'toStockLocation', 'actor']);

                return ['transfer' => $transfer, 'idempotent_replay' => false];
            }, 3);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000' && $idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = StockTransfer::withoutGlobalScopes()
                    ->where('actor_id', $actor->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    if (! in_array($existing->payload_hash, $acceptedHashes, true)) {
                        return $this->error(
                            'IDEMPOTENCY_CONFLICT',
                            'Idempotency key sudah digunakan dengan payload yang berbeda.',
                            409,
                        );
                    }
                    $existing->load(['product', 'fromStockLocation', 'toStockLocation', 'actor']);

                    return ['transfer' => $existing, 'idempotent_replay' => true];
                }
            }

            throw $e;
        }
    }

    /**
     * Inti transfer antar lokasi: geser qty fisik asal -> tujuan dan
     * catat stock_transfers + pasangan stock_movements
     * (transfer_out/transfer_in, pair_group sama, referensi
     * stock_transfer, qty sebelum/sesudah KEDUA lokasi, aktor).
     * Total agregat produk tidak berubah.
     *
     * Wajib dipanggil di dalam transaksi pemanggil dengan baris
     * product sudah dikunci (lockForUpdate) dan ketersediaan asal
     * (fisik - reservasi - hold) sudah divalidasi pemanggil;
     * $quantityPieces harus > 0. Dipakai transfer admin utama
     * (store <-> gudang luar, dua arah), tambah/edit naik qty
     * admin_gudang (store -> gudang luarnya), dan persetujuan
     * pengajuan admin_gudang (gudang luar -> store) agar semua
     * jalur konsisten dan tidak dobel hitung.
     */
    public function recordTransfer(
        Product $product,
        StockLocation $fromLocation,
        StockLocation $toLocation,
        int $quantityPieces,
        string $reason,
        User $actor,
        ?string $idempotencyKey = null,
        ?string $payloadHash = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        bool $writeAudit = true,
        string $broadcastReason = 'stock_transfer',
    ): StockTransfer {
        $this->stockLocations->ensureProductRows($product);
        $fromRow = $this->lockRow($product, $fromLocation);
        $toRow = $this->lockRow($product, $toLocation);
        $fromBefore = (int) $fromRow->quantity_pieces;
        $toBefore = (int) $toRow->quantity_pieces;
        $fromReservedBefore = (int) $fromRow->reserved_pieces;
        $toReservedBefore = (int) $toRow->reserved_pieces;

        $fromRow->quantity_pieces = $fromBefore - $quantityPieces;
        $fromRow->save();
        $toRow->quantity_pieces = $toBefore + $quantityPieces;
        $toRow->save();

        $product->has_stock_history = true;
        $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
        $product->save();

        $transfer = StockTransfer::withoutGlobalScopes()->create([
            'store_id' => (int) $actor->store_id,
            'product_id' => (int) $product->id,
            'item_code_snapshot' => $product->item_code,
            'product_name_snapshot' => $product->name,
            'from_stock_location_id' => (int) $fromLocation->id,
            'to_stock_location_id' => (int) $toLocation->id,
            'quantity_pieces' => $quantityPieces,
            'from_balance_before' => $fromBefore,
            'from_balance_after' => $fromBefore - $quantityPieces,
            'to_balance_before' => $toBefore,
            'to_balance_after' => $toBefore + $quantityPieces,
            'reason' => $reason,
            'actor_id' => (int) $actor->id,
            'idempotency_key' => $idempotencyKey !== null && $idempotencyKey !== '' ? $idempotencyKey : null,
            'payload_hash' => $payloadHash,
        ]);

        $pairGroupId = (string) Str::uuid();
        $aggregate = (int) $product->sellable_stock;
        foreach ([
            [
                'stock_location_id' => (int) $fromLocation->id,
                'from_stock_location_id' => (int) $fromLocation->id,
                'to_stock_location_id' => (int) $toLocation->id,
                'movement_type' => StockMovement::TYPE_TRANSFER_OUT,
                'quantity_delta' => -$quantityPieces,
                'location_balance_before' => $fromBefore,
                'location_balance_after' => $fromBefore - $quantityPieces,
                'reserved_before' => $fromReservedBefore,
                'reserved_after' => $fromReservedBefore,
            ],
            [
                'stock_location_id' => (int) $toLocation->id,
                'from_stock_location_id' => (int) $fromLocation->id,
                'to_stock_location_id' => (int) $toLocation->id,
                'movement_type' => StockMovement::TYPE_TRANSFER_IN,
                'quantity_delta' => $quantityPieces,
                'location_balance_before' => $toBefore,
                'location_balance_after' => $toBefore + $quantityPieces,
                'reserved_before' => $toReservedBefore,
                'reserved_after' => $toReservedBefore,
            ],
        ] as $movement) {
            StockMovement::withoutGlobalScopes()->create(array_merge($movement, [
                'store_id' => (int) $actor->store_id,
                'product_id' => (int) $product->id,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                'balance_before' => $aggregate,
                'balance_after' => $aggregate,
                'reference_type' => 'stock_transfer',
                'reference_id' => (int) $transfer->id,
                'pair_group_id' => $pairGroupId,
                'actor_id' => (int) $actor->id,
                'notes' => $reason,
            ]));
        }

        if ($writeAudit) {
            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'stock_transfer',
                'entity_id' => $transfer->id,
                'action' => 'stock_transfer.created',
                'changes' => [
                    'product_id' => (int) $product->id,
                    'item_code_snapshot' => $product->item_code,
                    'from_stock_location_id' => (int) $fromLocation->id,
                    'to_stock_location_id' => (int) $toLocation->id,
                    'direction' => $fromLocation->isStore() && $toLocation->isExternal()
                        ? StockTransfer::DIRECTION_STORE_TO_WAREHOUSE
                        : ($fromLocation->isExternal() && $toLocation->isStore()
                            ? StockTransfer::DIRECTION_WAREHOUSE_TO_STORE
                            : null),
                    'quantity_pieces' => $quantityPieces,
                    'from_balance_before' => $fromBefore,
                    'from_balance_after' => $fromBefore - $quantityPieces,
                    'to_balance_before' => $toBefore,
                    'to_balance_after' => $toBefore + $quantityPieces,
                    'reason' => $reason,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);
        }

        InventoryBroadcaster::dispatchAfterCommit(
            (int) $product->id,
            (int) $product->inventory_revision,
            $broadcastReason,
            (int) $actor->store_id,
        );

        return $transfer;
    }

    private function lockRow(Product $product, StockLocation $location): ProductStockLocation
    {
        $row = ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('stock_location_id', $location->id)
            ->lockForUpdate()
            ->first();

        if ($row !== null) {
            return $row;
        }

        return ProductStockLocation::withoutGlobalScopes()->create([
            'store_id' => (int) $product->store_id,
            'product_id' => (int) $product->id,
            'stock_location_id' => (int) $location->id,
            'quantity_pieces' => 0,
            'reserved_pieces' => 0,
        ]);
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
