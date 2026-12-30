<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockHold;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseChecklist;
use App\Support\InventoryBroadcaster;
use Illuminate\Support\Collection;

/**
 * Stok per lokasi (store + gudang luar) dan alokasi pesanan/hold.
 *
 * Invarian yang dijaga bersama pemanggil:
 * - products.sellable_stock = SUM(product_stock_locations.quantity_pieces)
 *   (stok FISIK layak jual; hanya berkurang saat checklist lokasi
 *   lengkap, transfer keluar, edit/hapus qty, atau operasi stok)
 * - products.reserved_stock = SUM(product_stock_locations.reserved_pieces)
 *   (bagian fisik yang dibooking pesanan confirmed/final yang
 *   checklist lokasinya belum lengkap; mencegah oversell)
 * - available per lokasi = quantity - reserved - hold aktif di lokasi itu.
 *
 * Semua method mutasi wajib dipanggil di dalam transaksi database yang
 * sudah mengunci baris product (lockForUpdate) agar reservasi/pengurangan
 * tiap lokasi atomik dan tidak oversell. Urutan alokasi selalu lokasi
 * store dulu, lalu gudang luar urut dibuat (id terkecil).
 */
class StockLocationService
{
    public function ensureStoreLocation(int $storeId): StockLocation
    {
        $location = StockLocation::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('type', StockLocation::TYPE_STORE)
            ->orderBy('id')
            ->first();

        if ($location !== null) {
            return $location;
        }

        return StockLocation::withoutGlobalScopes()->create([
            'store_id' => $storeId,
            'type' => StockLocation::TYPE_STORE,
            'name' => 'Store',
            'is_active' => true,
        ]);
    }

    /**
     * @return Collection<int, StockLocation>
     */
    public function locationsForStore(int $storeId, bool $lock = false): Collection
    {
        $query = StockLocation::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->allocationOrder();

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    public function resolveLocation(int $storeId, ?int $locationId): ?StockLocation
    {
        if ($locationId === null) {
            return $this->ensureStoreLocation($storeId);
        }

        return StockLocation::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->find($locationId);
    }

    /**
     * Baris stok per lokasi untuk satu barang, dikunci, lengkap dengan
     * rekonsiliasi terhadap total agregat di products.
     *
     * Rekonsiliasi menampung data lama/barang yang dibuat sebelum fitur
     * lokasi (belum punya baris lokasi): seluruh stok agregat dianggap
     * berada di lokasi store. Selisih agregat vs rincian (mis. saldo
     * diubah langsung di luar service ini) juga diserap lokasi store
     * agar invarian total selalu pulih sebelum alokasi dihitung.
     *
     * @return Collection<int, ProductStockLocation> keyed by stock_location_id
     */
    public function ensureProductRows(Product $product): Collection
    {
        $storeLocation = $this->ensureStoreLocation((int) $product->store_id);

        $rows = ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->orderBy('stock_location_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('stock_location_id');

        if ($rows->isEmpty()) {
            $row = ProductStockLocation::withoutGlobalScopes()->create([
                'store_id' => (int) $product->store_id,
                'product_id' => (int) $product->id,
                'stock_location_id' => (int) $storeLocation->id,
                'quantity_pieces' => (int) $product->sellable_stock,
                'reserved_pieces' => (int) $product->reserved_stock,
            ]);

            return collect([(int) $storeLocation->id => $row]);
        }

        $diffQty = (int) $product->sellable_stock - (int) $rows->sum('quantity_pieces');
        $diffReserved = (int) $product->reserved_stock - (int) $rows->sum('reserved_pieces');

        if ($diffQty !== 0 || $diffReserved !== 0) {
            $storeRow = $rows->get((int) $storeLocation->id);
            if ($storeRow === null) {
                $storeRow = ProductStockLocation::withoutGlobalScopes()->create([
                    'store_id' => (int) $product->store_id,
                    'product_id' => (int) $product->id,
                    'stock_location_id' => (int) $storeLocation->id,
                    'quantity_pieces' => 0,
                    'reserved_pieces' => 0,
                ]);
                $rows->put((int) $storeLocation->id, $storeRow);
            }

            $storeRow->quantity_pieces = max(0, (int) $storeRow->quantity_pieces + $diffQty);
            $storeRow->reserved_pieces = max(0, (int) $storeRow->reserved_pieces + $diffReserved);
            $storeRow->save();
        }

        return $rows;
    }

    /**
     * Ketersediaan per lokasi aktif, urut alokasi (store dulu).
     *
     * $excludeOrderId: reservasi/hold milik pesanan itu tidak dihitung
     * mengurangi ketersediaan (dipakai saat revisi/konversi hold agar
     * booking sendiri tidak terhitung dua kali).
     *
     * @return list<array{location: StockLocation, row: ProductStockLocation|null, quantity_pieces: int, reserved_pieces: int, held_pieces: int, available_pieces: int}>
     */
    public function availabilityByLocation(Product $product, ?int $excludeOrderId = null): array
    {
        $rows = $this->ensureProductRows($product);
        $locations = $this->locationsForStore((int) $product->store_id, lock: true)
            ->where('is_active', true)
            ->values();

        $heldByLocation = $this->heldPiecesByLocation((int) $product->id, $excludeOrderId);
        // Booking pesanan sendiri yang dikecualikan: bagian yang belum
        // terkurangi masih menahan reserved_pieces baris lokasi,
        // sedangkan bagian yang sudah terkurangi checklist (deducted)
        // sudah mengurangi quantity+reserved baris — bila revisi
        // melepasnya, qty fisik itu kembali, jadi ketersediaan
        // efektif ditambah deducted. Return offset sudah melepas
        // reserved-nya saat inspeksi retur, tidak dihitung lagi.
        $ownByLocation = $excludeOrderId !== null
            ? OrderItemStockAllocation::withoutGlobalScopes()
                ->where('order_id', $excludeOrderId)
                ->where('product_id', $product->id)
                ->where('status', OrderItemStockAllocation::STATUS_RESERVED)
                ->selectRaw(
                    'stock_location_id, SUM(quantity_pieces) as total, '
                    .'SUM(deducted_pieces) as deducted, SUM(return_offset_pieces) as offset_pieces'
                )
                ->groupBy('stock_location_id')
                ->get()
                ->keyBy('stock_location_id')
            : collect();

        $result = [];
        foreach ($locations as $location) {
            /** @var ProductStockLocation|null $row */
            $row = $rows->get((int) $location->id);
            $quantity = $row !== null ? (int) $row->quantity_pieces : 0;
            $reserved = $row !== null ? (int) $row->reserved_pieces : 0;
            $own = $ownByLocation->get($location->id);
            if ($own !== null) {
                $quantity += (int) $own->deducted;
                $reserved -= max(0, (int) $own->total - (int) $own->deducted - (int) $own->offset_pieces);
            }
            $held = (int) ($heldByLocation[$location->id] ?? 0);

            $result[] = [
                'location' => $location,
                'row' => $row,
                'quantity_pieces' => $quantity,
                'reserved_pieces' => max(0, $reserved),
                'held_pieces' => $held,
                'transfer_reserved_pieces' => $row !== null ? (int) ($row->transfer_reserved_pieces ?? 0) : 0,
                'available_pieces' => max(0, $quantity - max(0, $reserved) - $held - ($row !== null ? (int) ($row->transfer_reserved_pieces ?? 0) : 0)),
            ];
        }

        return $result;
    }

    /**
     * Rencana alokasi qty ke lokasi (store dulu, lalu gudang luar urut
     * dibuat). Null bila total tersedia tidak mencukupi.
     *
     * @return list<array{location: StockLocation, row: ProductStockLocation|null, quantity_pieces: int}>|null
     */
    public function planAllocation(Product $product, int $quantityPieces, ?int $excludeOrderId = null): ?array
    {
        if ($quantityPieces <= 0) {
            return [];
        }

        $remaining = $quantityPieces;
        $plan = [];

        foreach ($this->availabilityByLocation($product, $excludeOrderId) as $entry) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, $entry['available_pieces']);
            if ($take <= 0) {
                continue;
            }
            $plan[] = [
                'location' => $entry['location'],
                'row' => $entry['row'],
                'quantity_pieces' => $take,
            ];
            $remaining -= $take;
        }

        return $remaining === 0 ? $plan : null;
    }

    /**
     * Buat baris alokasi dari rencana. Status reserved sekaligus menaikkan
     * reserved_pieces baris lokasi; status held tidak mengubah baris
     * lokasi (ketersediaan hold dihitung dari alokasi held aktif).
     *
     * @param  list<array{location: StockLocation, row: ProductStockLocation|null, quantity_pieces: int}>  $plan
     * @return Collection<int, OrderItemStockAllocation>
     */
    public function createAllocations(
        Order $order,
        ?OrderItem $orderItem,
        ?StockHold $stockHold,
        Product $product,
        array $plan,
        string $status,
    ): Collection {
        $allocations = collect();

        foreach ($plan as $entry) {
            $location = $entry['location'];
            $row = $entry['row'] ?? $this->rowFor($product, $location);

            if ($status === OrderItemStockAllocation::STATUS_RESERVED) {
                $row->reserved_pieces = (int) $row->reserved_pieces + $entry['quantity_pieces'];
                $row->save();
            }

            $allocations->push(OrderItemStockAllocation::withoutGlobalScopes()->create([
                'store_id' => (int) $order->store_id,
                'order_id' => (int) $order->id,
                'order_item_id' => $orderItem?->id,
                'stock_hold_id' => $stockHold?->id,
                'product_id' => (int) $product->id,
                'stock_location_id' => (int) $location->id,
                'item_code_snapshot' => $orderItem?->item_code_snapshot ?? $product->item_code,
                'product_name_snapshot' => $orderItem?->product_name_snapshot ?? $product->name,
                'location_name_snapshot' => $location->name,
                'location_type_snapshot' => $location->type,
                'quantity_pieces' => $entry['quantity_pieces'],
                'returned_pieces' => 0,
                'deducted_pieces' => 0,
                'return_offset_pieces' => 0,
                'status' => $status,
            ]));
        }

        return $allocations;
    }

    /**
     * Reservasi satu baris pesanan confirmed ke lokasi-lokasi asal.
     * Null bila stok tersedia total tidak mencukupi (tidak ada alokasi
     * parsial yang tertinggal karena pemanggil berada dalam transaksi
     * dan wajib membatalkan/mengembalikan error sebelum commit... rencana
     * dihitung penuh dulu, jadi null berarti belum ada yang ditulis).
     *
     * @return Collection<int, OrderItemStockAllocation>|null
     */
    public function reserveForOrderItem(Order $order, OrderItem $item, Product $product): ?Collection
    {
        $plan = $this->planAllocation($product, (int) $item->total_pieces);
        if ($plan === null) {
            return null;
        }

        return $this->createAllocations(
            $order, $item, null, $product, $plan,
            OrderItemStockAllocation::STATUS_RESERVED,
        );
    }

    /**
     * Alokasi hold draft ke lokasi. Null bila tidak mencukupi.
     *
     * @return Collection<int, OrderItemStockAllocation>|null
     */
    public function allocateHold(Order $order, ?OrderItem $item, StockHold $hold, Product $product, int $quantityPieces): ?Collection
    {
        $plan = $this->planAllocation($product, $quantityPieces, excludeOrderId: (int) $order->id);
        if ($plan === null) {
            return null;
        }

        return $this->createAllocations(
            $order, $item, $hold, $product, $plan,
            OrderItemStockAllocation::STATUS_HELD,
        );
    }

    /**
     * Konversi alokasi held milik pesanan+barang menjadi reserved saat
     * konfirmasi, mempertahankan lokasi asal hold. Null bila jumlah
     * held tidak sama persis dengan qty baris (hold kedaluwarsa/sebagian).
     *
     * @return Collection<int, OrderItemStockAllocation>|null
     */
    public function convertHoldsToReserved(Order $order, OrderItem $item, Product $product): ?Collection
    {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('product_id', $product->id)
            ->where('status', OrderItemStockAllocation::STATUS_HELD)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ((int) $allocations->sum('quantity_pieces') !== (int) $item->total_pieces) {
            return null;
        }

        $rows = $this->ensureProductRows($product);

        foreach ($allocations as $allocation) {
            $row = $rows->get((int) $allocation->stock_location_id)
                ?? $this->rowFor($product, $allocation->stockLocation()->withoutGlobalScopes()->firstOrFail());
            $row->reserved_pieces = (int) $row->reserved_pieces + (int) $allocation->quantity_pieces;
            $row->save();

            $allocation->status = OrderItemStockAllocation::STATUS_RESERVED;
            $allocation->order_item_id = (int) $item->id;
            $allocation->save();
        }

        return $allocations;
    }

    /**
     * Lepaskan alokasi (cancel/revisi/expire) persis ke lokasi asal.
     *
     * - Bagian yang belum terkurangi checklist: hanya reservasi yang
     *   dilepas, stok fisik TIDAK berubah (log reservation_released,
     *   delta 0, saldo reservasi sebelum/sesudah tercatat).
     * - Bagian yang sudah terkurangi checklist (cancel/revisi setelah
     *   checklist lokasi lengkap): qty fisik kembali ke lokasi asal
     *   dan agregat sellable ikut naik (log cancel_restock /
     *   revision_restock). Pemanggil TIDAK boleh menaikkan agregat
     *   lagi untuk bagian ini; ringkasan per produk dikembalikan agar
     *   pemanggil menyesuaikan reserved_stock agregat hanya sebesar
     *   bagian yang belum terkurangi.
     *
     * Log movement hanya ditulis bila $actor diberikan (expire oleh
     * sistem tanpa aktor tidak punya siapa untuk dicatat).
     *
     * @param  Collection<int, OrderItemStockAllocation>  $allocations
     * @return array<int, array{released_reserved_pieces: int, restocked_pieces: int}>
     *         keyed by product_id
     */
    public function releaseAllocations(
        Collection $allocations,
        string $newStatus,
        ?User $actor = null,
        string $restockMovementType = StockMovement::TYPE_CANCEL_RESTOCK,
        ?string $notes = null,
    ): array {
        $summary = [];

        foreach ($allocations as $allocation) {
            $productId = $allocation->product_id !== null ? (int) $allocation->product_id : null;
            if ($productId !== null) {
                $summary[$productId] ??= ['released_reserved_pieces' => 0, 'restocked_pieces' => 0];
            }

            if ($allocation->status === OrderItemStockAllocation::STATUS_RESERVED) {
                $deducted = (int) $allocation->deducted_pieces;
                $offset = (int) $allocation->return_offset_pieces;
                $stillReserved = max(0, (int) $allocation->quantity_pieces - $deducted - $offset);

                $row = $productId !== null
                    ? ProductStockLocation::withoutGlobalScopes()
                        ->where('product_id', $productId)
                        ->where('stock_location_id', $allocation->stock_location_id)
                        ->lockForUpdate()
                        ->first()
                    : null;
                $product = $productId !== null
                    ? Product::withoutGlobalScopes()->withTrashed()->lockForUpdate()->find($productId)
                    : null;

                $locationBefore = $row !== null ? (int) $row->quantity_pieces : 0;
                $reservedBefore = $row !== null ? (int) $row->reserved_pieces : 0;
                $aggregateBefore = $product !== null ? (int) $product->sellable_stock : $locationBefore;

                if ($row !== null) {
                    $row->reserved_pieces = max(0, $reservedBefore - $stillReserved);
                    if ($deducted > 0) {
                        $row->quantity_pieces = $locationBefore + $deducted;
                    }
                    $row->save();
                }
                if ($product !== null && $deducted > 0) {
                    $product->sellable_stock = $aggregateBefore + $deducted;
                    $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                    $product->save();
                    InventoryBroadcaster::dispatchAfterCommit(
                        (int) $product->id,
                        (int) $product->inventory_revision,
                        $restockMovementType,
                        (int) $product->store_id,
                    );
                }

                if ($productId !== null) {
                    $summary[$productId]['released_reserved_pieces'] += $stillReserved;
                    $summary[$productId]['restocked_pieces'] += $deducted;
                }

                if ($actor !== null && ($stillReserved > 0 || $deducted > 0)) {
                    StockMovement::withoutGlobalScopes()->create([
                        'store_id' => (int) $allocation->store_id,
                        'product_id' => $productId,
                        'stock_location_id' => (int) $allocation->stock_location_id,
                        'from_stock_location_id' => (int) $allocation->stock_location_id,
                        'to_stock_location_id' => (int) $allocation->stock_location_id,
                        'item_code_snapshot' => $allocation->item_code_snapshot,
                        'product_name_snapshot' => $allocation->product_name_snapshot,
                        'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                        'movement_type' => $deducted > 0
                            ? $restockMovementType
                            : StockMovement::TYPE_RESERVATION_RELEASED,
                        'quantity_delta' => $deducted,
                        'balance_before' => $aggregateBefore,
                        'balance_after' => $aggregateBefore + $deducted,
                        'location_balance_before' => $locationBefore,
                        'location_balance_after' => $locationBefore + $deducted,
                        'reserved_before' => $reservedBefore,
                        'reserved_after' => max(0, $reservedBefore - $stillReserved),
                        'reference_type' => 'order',
                        'reference_id' => (int) $allocation->order_id,
                        'actor_id' => (int) $actor->id,
                        'notes' => $notes,
                    ]);
                }
            } elseif ($allocation->status === OrderItemStockAllocation::STATUS_HELD && $actor !== null) {
                // Hold draft dilepas: stok fisik/reservasi tidak
                // berubah, tetapi pelepasannya tetap tercatat.
                $row = $productId !== null
                    ? ProductStockLocation::withoutGlobalScopes()
                        ->where('product_id', $productId)
                        ->where('stock_location_id', $allocation->stock_location_id)
                        ->first()
                    : null;
                $locationBalance = $row !== null ? (int) $row->quantity_pieces : 0;
                $reservedBalance = $row !== null ? (int) $row->reserved_pieces : 0;

                StockMovement::withoutGlobalScopes()->create([
                    'store_id' => (int) $allocation->store_id,
                    'product_id' => $productId,
                    'stock_location_id' => (int) $allocation->stock_location_id,
                    'from_stock_location_id' => (int) $allocation->stock_location_id,
                    'to_stock_location_id' => (int) $allocation->stock_location_id,
                    'item_code_snapshot' => $allocation->item_code_snapshot,
                    'product_name_snapshot' => $allocation->product_name_snapshot,
                    'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                    'movement_type' => StockMovement::TYPE_RESERVATION_RELEASED,
                    'quantity_delta' => 0,
                    'balance_before' => $locationBalance,
                    'balance_after' => $locationBalance,
                    'location_balance_before' => $locationBalance,
                    'location_balance_after' => $locationBalance,
                    'reserved_before' => $reservedBalance,
                    'reserved_after' => $reservedBalance,
                    'reference_type' => 'order',
                    'reference_id' => (int) $allocation->order_id,
                    'actor_id' => (int) $actor->id,
                    'notes' => $notes,
                ]);
            }

            $allocation->status = $newStatus;
            $allocation->save();
        }

        return $summary;
    }

    /**
     * @return array<int, array{released_reserved_pieces: int, restocked_pieces: int}>
     */
    public function releaseOrderReservedAllocations(
        int $orderId,
        ?User $actor = null,
        string $restockMovementType = StockMovement::TYPE_CANCEL_RESTOCK,
        ?string $notes = null,
    ): array {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('status', OrderItemStockAllocation::STATUS_RESERVED)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return $this->releaseAllocations(
            $allocations,
            OrderItemStockAllocation::STATUS_RELEASED,
            $actor,
            $restockMovementType,
            $notes,
        );
    }

    /**
     * @param  list<int>  $holdIds
     */
    public function releaseHoldAllocations(
        array $holdIds,
        string $newStatus = OrderItemStockAllocation::STATUS_RELEASED,
        ?User $actor = null,
        ?string $notes = null,
    ): void {
        if ($holdIds === []) {
            return;
        }

        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->whereIn('stock_hold_id', $holdIds)
            ->where('status', OrderItemStockAllocation::STATUS_HELD)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->releaseAllocations($allocations, $newStatus, $actor, notes: $notes);
    }

    public function releaseOrderHoldAllocations(
        int $orderId,
        string $newStatus = OrderItemStockAllocation::STATUS_RELEASED,
        ?User $actor = null,
        ?string $notes = null,
    ): void {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('status', OrderItemStockAllocation::STATUS_HELD)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->releaseAllocations($allocations, $newStatus, $actor, notes: $notes);
    }

    /**
     * Finalisasi: alokasi reserved menjadi consumed (tercatat untuk
     * retur), TANPA mengurangi stok fisik maupun reservasi lokasi.
     * Pengurangan stok hanya terjadi saat checklist lokasi lengkap
     * (deductChecklistAllocations), sebelum atau sesudah finalisasi,
     * tepat sekali. Reservasi lokasi tetap menahan ketersediaan
     * sampai checklist lengkap agar tidak oversell.
     */
    public function finalizeOrderAllocations(int $orderId): void
    {
        OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('status', OrderItemStockAllocation::STATUS_RESERVED)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(function (OrderItemStockAllocation $allocation): void {
                $allocation->status = OrderItemStockAllocation::STATUS_CONSUMED;
                $allocation->save();
            });
    }

    /**
     * Kurangi stok fisik lokasi checklist yang baru lengkap, tepat
     * sekali per alokasi. Idempoten: alokasi yang sudah terkurangi
     * penuh (deducted + return offset = qty) dilewati, sehingga
     * checklist dibuka lagi lalu diselesaikan ulang, finalisasi
     * sebelum/sesudah checklist, dan complete() berulang tidak
     * mengurangi dua kali.
     *
     * Wajib di dalam transaksi pemanggil; baris alokasi, produk, dan
     * stok lokasi dikunci di sini urut id produk.
     *
     * @return array{deducted_pieces: int, already_deducted: bool,
     *               movements: list<array<string, mixed>>,
     *               stock_transitions: list<array{product: Product, before: int, after: int}>}
     */
    public function deductChecklistAllocations(
        Order $order,
        WarehouseChecklist $checklist,
        User $actor,
    ): array {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('stock_location_id', $checklist->stock_location_id)
            ->whereIn('status', [
                OrderItemStockAllocation::STATUS_RESERVED,
                OrderItemStockAllocation::STATUS_CONSUMED,
            ])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $movements = [];
        $transitions = [];
        $totalDeducted = 0;
        $now = now();

        foreach ($allocations as $allocation) {
            $remaining = $allocation->remainingDeductionPieces();
            if ($remaining <= 0) {
                continue;
            }

            $product = $allocation->product_id !== null
                ? Product::withoutGlobalScopes()->withTrashed()
                    ->lockForUpdate()->find($allocation->product_id)
                : null;
            $row = $allocation->product_id !== null
                ? ProductStockLocation::withoutGlobalScopes()
                    ->where('product_id', $allocation->product_id)
                    ->where('stock_location_id', $allocation->stock_location_id)
                    ->lockForUpdate()
                    ->first()
                : null;

            $locationBefore = $row !== null ? (int) $row->quantity_pieces : 0;
            $reservedBefore = $row !== null ? (int) $row->reserved_pieces : 0;
            $aggregateBefore = $product !== null ? (int) $product->sellable_stock : $locationBefore;

            if ($row !== null) {
                $row->quantity_pieces = max(0, $locationBefore - $remaining);
                $row->reserved_pieces = max(0, $reservedBefore - $remaining);
                $row->save();
            }
            if ($product !== null) {
                $product->sellable_stock = max(0, $aggregateBefore - $remaining);
                $product->reserved_stock = max(0, (int) $product->reserved_stock - $remaining);
                $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                $product->save();
                InventoryBroadcaster::dispatchAfterCommit(
                    (int) $product->id,
                    (int) $product->inventory_revision,
                    'checklist_stock_deducted',
                    (int) $product->store_id,
                );
                $transitions[] = [
                    'product' => $product,
                    'before' => $aggregateBefore,
                    'after' => (int) $product->sellable_stock,
                ];
            }

            $allocation->deducted_pieces = (int) $allocation->deducted_pieces + $remaining;
            $allocation->deducted_at = $now;
            $allocation->deducted_by = (int) $actor->id;
            $allocation->save();

            $movement = StockMovement::withoutGlobalScopes()->create([
                'store_id' => (int) $order->store_id,
                'product_id' => $allocation->product_id,
                'stock_location_id' => (int) $allocation->stock_location_id,
                'from_stock_location_id' => (int) $allocation->stock_location_id,
                'to_stock_location_id' => null,
                'item_code_snapshot' => $allocation->item_code_snapshot,
                'product_name_snapshot' => $allocation->product_name_snapshot,
                'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                'movement_type' => StockMovement::TYPE_CHECKLIST_DEDUCTION,
                'quantity_delta' => -$remaining,
                'balance_before' => $aggregateBefore,
                'balance_after' => $aggregateBefore - $remaining,
                'location_balance_before' => $locationBefore,
                'location_balance_after' => $locationBefore - $remaining,
                'reserved_before' => $reservedBefore,
                'reserved_after' => max(0, $reservedBefore - $remaining),
                'reference_type' => 'warehouse_checklist',
                'reference_id' => (int) $checklist->id,
                'actor_id' => (int) $actor->id,
                'notes' => "Checklist pesanan {$order->order_number} lengkap; stok lokasi berkurang.",
            ]);

            $movements[] = [
                'id' => (int) $movement->id,
                'product_id' => $allocation->product_id !== null ? (int) $allocation->product_id : null,
                'stock_location_id' => (int) $allocation->stock_location_id,
                'quantity_delta' => -$remaining,
                'location_balance_before' => $locationBefore,
                'location_balance_after' => $locationBefore - $remaining,
            ];
            $totalDeducted += $remaining;
        }

        $alreadyDeducted = $totalDeducted === 0 && $checklist->stock_deducted_at !== null;

        if ($checklist->stock_deducted_at === null) {
            $checklist->stock_deducted_at = $now;
            $checklist->stock_deducted_by = (int) $actor->id;
            $checklist->save();
        }

        return [
            'deducted_pieces' => $totalDeducted,
            'already_deducted' => $alreadyDeducted,
            'movements' => $movements,
            'stock_transitions' => $transitions,
        ];
    }

    /**
     * Retur terinspeksi sellable ditangani terhadap alokasi consumed
     * baris pesanan penjualan itu, urut alokasi (store dulu):
     *
     * - Bagian yang stoknya sudah berkurang lewat checklist lengkap
     *   (deducted) kembali ke stok fisik lokasi asal (restock).
     * - Bagian yang checklist-nya belum lengkap (belum berkurang)
     *   TIDAK menambah stok fisik — itu akan menggelembungkan stok —
     *   melainkan menjadi return offset: reservasi lokasi dilepas
     *   (barang retur kembali tersedia) dan checklist kelak tidak
     *   mengurangi bagian itu. Log return_offset delta 0.
     * - Sisa tanpa alokasi asal (data sangat lama, stok dianggap sudah
     *   berkurang cara lama) masuk lokasi store sebagai restock.
     *
     * Pemanggil menaikkan products.sellable_stock agregat sebesar
     * restocked_pieces dan menurunkan reserved_stock sebesar
     * offset_pieces, WAJIB SETELAH method ini: ensureProductRows
     * menyerap selisih agregat vs rincian lokasi ke lokasi store,
     * sehingga agregat yang sudah terlanjur berubah akan terhitung
     * dua kali.
     *
     * @return array{breakdown: list<array{stock_location_id: int, restocked_pieces: int, offset_pieces: int}>,
     *               restocked_pieces: int, offset_pieces: int}
     */
    public function restockReturnedToOrigin(
        Product $product,
        ?int $orderItemId,
        int $quantityPieces,
        ?User $actor = null,
        ?int $inspectionId = null,
        ?string $notes = null,
        ?int $aggregateBalanceBefore = null,
    ): array {
        $result = ['breakdown' => [], 'restocked_pieces' => 0, 'offset_pieces' => 0];
        if ($quantityPieces <= 0) {
            return $result;
        }

        $this->ensureProductRows($product);
        $remaining = $quantityPieces;
        $aggregateBefore = $aggregateBalanceBefore ?? (int) $product->sellable_stock;
        $aggregateRestockedSoFar = 0;

        $recordMovement = function (
            int $locationId,
            string $type,
            int $delta,
            int $locationBefore,
            int $reservedBefore,
            int $reservedAfter,
            ?OrderItemStockAllocation $allocation,
        ) use ($product, $actor, $inspectionId, $notes, $aggregateBefore, &$aggregateRestockedSoFar): void {
            if ($actor === null) {
                return;
            }
            StockMovement::withoutGlobalScopes()->create([
                'store_id' => (int) $product->store_id,
                'product_id' => (int) $product->id,
                'stock_location_id' => $locationId,
                'from_stock_location_id' => $type === StockMovement::TYPE_RETURN_OFFSET ? $locationId : null,
                'to_stock_location_id' => $locationId,
                'item_code_snapshot' => $allocation?->item_code_snapshot ?? $product->item_code,
                'product_name_snapshot' => $allocation?->product_name_snapshot ?? $product->name,
                'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                'movement_type' => $type,
                'quantity_delta' => $delta,
                'balance_before' => $aggregateBefore + $aggregateRestockedSoFar,
                'balance_after' => $aggregateBefore + $aggregateRestockedSoFar + $delta,
                'location_balance_before' => $locationBefore,
                'location_balance_after' => $locationBefore + $delta,
                'reserved_before' => $reservedBefore,
                'reserved_after' => $reservedAfter,
                'reference_type' => 'sales_return_inspection',
                'reference_id' => $inspectionId ?? 0,
                'actor_id' => (int) $actor->id,
                'notes' => $notes,
            ]);
            $aggregateRestockedSoFar += $delta;
        };

        if ($orderItemId !== null) {
            $allocations = OrderItemStockAllocation::withoutGlobalScopes()
                ->where('order_item_id', $orderItemId)
                ->where('product_id', $product->id)
                ->where('status', OrderItemStockAllocation::STATUS_CONSUMED)
                ->join('stock_locations', 'stock_locations.id', '=', 'order_item_stock_allocations.stock_location_id')
                ->orderByRaw("CASE WHEN stock_locations.type = 'store' THEN 0 ELSE 1 END ASC")
                ->orderBy('stock_locations.id')
                ->orderBy('order_item_stock_allocations.id')
                ->select('order_item_stock_allocations.*')
                ->lockForUpdate()
                ->get();

            foreach ($allocations as $allocation) {
                if ($remaining <= 0) {
                    break;
                }
                $alreadyRestocked = max(0, (int) $allocation->returned_pieces - (int) $allocation->return_offset_pieces);
                $restockCapacity = max(0, (int) $allocation->deducted_pieces - $alreadyRestocked);
                $offsetCapacity = max(0, (int) $allocation->quantity_pieces
                    - (int) $allocation->deducted_pieces
                    - (int) $allocation->return_offset_pieces);
                if ($restockCapacity + $offsetCapacity <= 0) {
                    continue;
                }

                $takeRestock = min($remaining, $restockCapacity);
                $takeOffset = min($remaining - $takeRestock, $offsetCapacity);
                if ($takeRestock + $takeOffset <= 0) {
                    continue;
                }

                $row = ProductStockLocation::withoutGlobalScopes()
                    ->where('product_id', $product->id)
                    ->where('stock_location_id', $allocation->stock_location_id)
                    ->lockForUpdate()
                    ->first();
                $locationBefore = $row !== null ? (int) $row->quantity_pieces : 0;
                $reservedBefore = $row !== null ? (int) $row->reserved_pieces : 0;
                $reservedAfter = max(0, $reservedBefore - $takeOffset);

                if ($row !== null) {
                    $row->quantity_pieces = $locationBefore + $takeRestock;
                    $row->reserved_pieces = $reservedAfter;
                    $row->save();
                }

                $allocation->returned_pieces = (int) $allocation->returned_pieces + $takeRestock + $takeOffset;
                $allocation->return_offset_pieces = (int) $allocation->return_offset_pieces + $takeOffset;
                $allocation->save();

                if ($takeRestock > 0) {
                    $recordMovement(
                        (int) $allocation->stock_location_id,
                        'return_inspection_sellable',
                        $takeRestock,
                        $locationBefore,
                        $reservedBefore,
                        $reservedAfter,
                        $allocation,
                    );
                }
                if ($takeOffset > 0) {
                    $recordMovement(
                        (int) $allocation->stock_location_id,
                        StockMovement::TYPE_RETURN_OFFSET,
                        0,
                        $locationBefore + $takeRestock,
                        $reservedBefore,
                        $reservedAfter,
                        $allocation,
                    );
                }

                $result['breakdown'][] = [
                    'stock_location_id' => (int) $allocation->stock_location_id,
                    'restocked_pieces' => $takeRestock,
                    'offset_pieces' => $takeOffset,
                ];
                $result['restocked_pieces'] += $takeRestock;
                $result['offset_pieces'] += $takeOffset;
                $remaining -= $takeRestock + $takeOffset;
            }
        }

        if ($remaining > 0) {
            $storeLocation = $this->ensureStoreLocation((int) $product->store_id);
            $row = ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('stock_location_id', $storeLocation->id)
                ->lockForUpdate()
                ->first();
            $locationBefore = $row !== null ? (int) $row->quantity_pieces : 0;
            $reservedBalance = $row !== null ? (int) $row->reserved_pieces : 0;
            $this->addQuantityToLocation($product, (int) $storeLocation->id, $remaining);
            $recordMovement(
                (int) $storeLocation->id,
                'return_inspection_sellable',
                $remaining,
                $locationBefore,
                $reservedBalance,
                $reservedBalance,
                null,
            );
            $result['breakdown'][] = [
                'stock_location_id' => (int) $storeLocation->id,
                'restocked_pieces' => $remaining,
                'offset_pieces' => 0,
            ];
            $result['restocked_pieces'] += $remaining;
        }

        return $result;
    }

    /**
     * Tambah/kurangi qty fisik satu lokasi (baris dibuat bila belum ada).
     * Agregat products adalah tanggung jawab pemanggil.
     */
    public function addQuantityToLocation(Product $product, int $locationId, int $deltaPieces): ProductStockLocation
    {
        $location = StockLocation::withoutGlobalScopes()->findOrFail($locationId);
        $row = $this->rowFor($product, $location);
        $row->quantity_pieces = (int) $row->quantity_pieces + $deltaPieces;
        $row->save();

        return $row;
    }

    /**
     * Kurangi qty fisik dari lokasi tertentu, atau store-dulu bila
     * lokasi tidak ditentukan, tanpa menyentuh bagian ter-reservasi/
     * ter-hold. False bila ketersediaan tidak mencukupi (belum ada
     * perubahan yang ditulis untuk rencana yang gagal di tengah jalan:
     * rencana dihitung penuh sebelum diterapkan).
     */
    public function decreaseAvailableQuantity(Product $product, int $quantityPieces, ?int $locationId = null): bool
    {
        if ($quantityPieces <= 0) {
            return true;
        }

        $availability = $this->availabilityByLocation($product);
        if ($locationId !== null) {
            $availability = array_values(array_filter(
                $availability,
                fn (array $entry): bool => (int) $entry['location']->id === $locationId,
            ));
        }

        $remaining = $quantityPieces;
        $plan = [];
        foreach ($availability as $entry) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, $entry['available_pieces']);
            if ($take > 0) {
                $plan[] = [$entry['location'], $take];
                $remaining -= $take;
            }
        }

        if ($remaining > 0) {
            return false;
        }

        foreach ($plan as [$location, $take]) {
            $this->addQuantityToLocation($product, (int) $location->id, -$take);
        }

        return true;
    }

    /**
     * Hold aktif (belum kedaluwarsa) per lokasi untuk satu barang.
     *
     * @return Collection<int, int> keyed by stock_location_id
     */
    public function heldPiecesByLocation(int $productId, ?int $excludeOrderId = null): Collection
    {
        return OrderItemStockAllocation::withoutGlobalScopes()
            ->join('stock_holds', 'stock_holds.id', '=', 'order_item_stock_allocations.stock_hold_id')
            ->where('order_item_stock_allocations.product_id', $productId)
            ->where('order_item_stock_allocations.status', OrderItemStockAllocation::STATUS_HELD)
            ->where('stock_holds.status', StockHold::STATUS_ACTIVE)
            ->where('stock_holds.expires_at', '>', now())
            ->when($excludeOrderId !== null, fn ($q) => $q->where('order_item_stock_allocations.order_id', '!=', $excludeOrderId))
            ->selectRaw('order_item_stock_allocations.stock_location_id as location_id, SUM(order_item_stock_allocations.quantity_pieces) as total')
            ->groupBy('order_item_stock_allocations.stock_location_id')
            ->pluck('total', 'location_id')
            ->map(fn ($total): int => (int) $total);
    }

    public function heldPiecesAtLocation(int $productId, int $locationId): int
    {
        return (int) ($this->heldPiecesByLocation($productId)[$locationId] ?? 0);
    }

    /**
     * Payload rincian lokasi untuk serializer produk (admin/sales):
     * semua lokasi store itu (termasuk qty 0), urut store dulu.
     *
     * @return list<array<string, mixed>>
     */
    public function payloadForProduct(Product $product): array
    {
        $locations = $this->locationsForStore((int) $product->store_id);

        $rows = $product->relationLoaded('stockLocationRows')
            ? $product->stockLocationRows->keyBy('stock_location_id')
            : ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->get()
                ->keyBy('stock_location_id');

        $heldByLocation = $this->heldPiecesByLocation((int) $product->id);

        // Barang lama tanpa baris lokasi / selisih agregat: tampilkan
        // selisihnya di lokasi store (tanpa menulis saat membaca).
        $diffQty = (int) $product->sellable_stock - (int) $rows->sum('quantity_pieces');
        $diffReserved = (int) $product->reserved_stock - (int) $rows->sum('reserved_pieces');

        $payload = [];
        foreach ($locations as $location) {
            /** @var ProductStockLocation|null $row */
            $row = $rows->get((int) $location->id);
            $quantity = $row !== null ? (int) $row->quantity_pieces : 0;
            $reserved = $row !== null ? (int) $row->reserved_pieces : 0;
            if ($location->isStore()) {
                $quantity += $diffQty;
                $reserved += $diffReserved;
            }
            $held = (int) ($heldByLocation[$location->id] ?? 0);

            $payload[] = [
                'id' => (int) $location->id,
                'name' => $location->name,
                'type' => $location->type,
                'label' => $location->label(),
                'is_active' => (bool) $location->is_active,
                // quantity/physical = stok fisik lokasi (belum
                // berkurang sebelum checklist lokasi lengkap);
                // available = fisik - reservasi - hold (anti oversell).
                'quantity_pieces' => $quantity,
                'physical_pieces' => $quantity,
                'reserved_pieces' => $reserved,
                'held_pieces' => $held,
                'transfer_reserved_pieces' => $row !== null ? (int) ($row->transfer_reserved_pieces ?? 0) : 0,
                'available_pieces' => max(0, $quantity - $reserved - $held - ($row !== null ? (int) ($row->transfer_reserved_pieces ?? 0) : 0)),
            ];
        }

        return $payload;
    }

    private function rowFor(Product $product, StockLocation $location): ProductStockLocation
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
}
