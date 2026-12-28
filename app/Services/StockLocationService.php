<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockHold;
use App\Models\StockLocation;
use Illuminate\Support\Collection;

/**
 * Stok per lokasi (store + gudang luar) dan alokasi pesanan/hold.
 *
 * Invarian yang dijaga bersama pemanggil:
 * - products.sellable_stock = SUM(product_stock_locations.quantity_pieces)
 * - products.reserved_stock = SUM(product_stock_locations.reserved_pieces)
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
        $ownReservedByLocation = $excludeOrderId !== null
            ? OrderItemStockAllocation::withoutGlobalScopes()
                ->where('order_id', $excludeOrderId)
                ->where('product_id', $product->id)
                ->where('status', OrderItemStockAllocation::STATUS_RESERVED)
                ->selectRaw('stock_location_id, SUM(quantity_pieces) as total')
                ->groupBy('stock_location_id')
                ->pluck('total', 'stock_location_id')
            : collect();

        $result = [];
        foreach ($locations as $location) {
            /** @var ProductStockLocation|null $row */
            $row = $rows->get((int) $location->id);
            $quantity = $row !== null ? (int) $row->quantity_pieces : 0;
            $reserved = $row !== null ? (int) $row->reserved_pieces : 0;
            $reserved -= (int) ($ownReservedByLocation[$location->id] ?? 0);
            $held = (int) ($heldByLocation[$location->id] ?? 0);

            $result[] = [
                'location' => $location,
                'row' => $row,
                'quantity_pieces' => $quantity,
                'reserved_pieces' => max(0, $reserved),
                'held_pieces' => $held,
                'available_pieces' => max(0, $quantity - max(0, $reserved) - $held),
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
     * Lepaskan alokasi (cancel/revisi/expire): reserved_pieces lokasi
     * dikembalikan persis ke lokasi asal alokasi.
     *
     * @param  Collection<int, OrderItemStockAllocation>  $allocations
     */
    public function releaseAllocations(Collection $allocations, string $newStatus): void
    {
        foreach ($allocations as $allocation) {
            if ($allocation->status === OrderItemStockAllocation::STATUS_RESERVED) {
                $row = ProductStockLocation::withoutGlobalScopes()
                    ->where('product_id', $allocation->product_id)
                    ->where('stock_location_id', $allocation->stock_location_id)
                    ->lockForUpdate()
                    ->first();
                if ($row !== null) {
                    $row->reserved_pieces = max(0, (int) $row->reserved_pieces - (int) $allocation->quantity_pieces);
                    $row->save();
                }
            }

            $allocation->status = $newStatus;
            $allocation->save();
        }
    }

    public function releaseOrderReservedAllocations(int $orderId): void
    {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('status', OrderItemStockAllocation::STATUS_RESERVED)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->releaseAllocations($allocations, OrderItemStockAllocation::STATUS_RELEASED);
    }

    /**
     * @param  list<int>  $holdIds
     */
    public function releaseHoldAllocations(array $holdIds, string $newStatus = OrderItemStockAllocation::STATUS_RELEASED): void
    {
        if ($holdIds === []) {
            return;
        }

        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->whereIn('stock_hold_id', $holdIds)
            ->where('status', OrderItemStockAllocation::STATUS_HELD)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->releaseAllocations($allocations, $newStatus);
    }

    public function releaseOrderHoldAllocations(int $orderId, string $newStatus = OrderItemStockAllocation::STATUS_RELEASED): void
    {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('status', OrderItemStockAllocation::STATUS_HELD)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->releaseAllocations($allocations, $newStatus);
    }

    /**
     * Finalisasi: stok fisik dan reservasi tiap lokasi asal berkurang,
     * alokasi menjadi consumed (tetap tercatat untuk tujuan retur).
     */
    public function consumeOrderAllocations(int $orderId): void
    {
        $allocations = OrderItemStockAllocation::withoutGlobalScopes()
            ->where('order_id', $orderId)
            ->where('status', OrderItemStockAllocation::STATUS_RESERVED)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($allocations as $allocation) {
            $row = ProductStockLocation::withoutGlobalScopes()
                ->where('product_id', $allocation->product_id)
                ->where('stock_location_id', $allocation->stock_location_id)
                ->lockForUpdate()
                ->first();
            if ($row !== null) {
                $row->quantity_pieces = max(0, (int) $row->quantity_pieces - (int) $allocation->quantity_pieces);
                $row->reserved_pieces = max(0, (int) $row->reserved_pieces - (int) $allocation->quantity_pieces);
                $row->save();
            }

            $allocation->status = OrderItemStockAllocation::STATUS_CONSUMED;
            $allocation->save();
        }
    }

    /**
     * Retur terinspeksi sellable kembali ke lokasi asal alokasi consumed
     * baris pesanan penjualan itu, urut alokasi (store dulu). Sisa yang
     * tidak punya alokasi asal (data sangat lama) masuk lokasi store.
     * Pemanggil tetap menaikkan products.sellable_stock agregat, dan
     * WAJIB melakukannya SETELAH method ini: ensureProductRows
     * menyerap selisih agregat vs rincian lokasi ke lokasi store,
     * sehingga agregat yang sudah terlanjur naik akan terhitung dua
     * kali (sekali oleh rekonsiliasi, sekali oleh restock alokasi).
     *
     * @return list<array{stock_location_id: int, quantity_pieces: int}>
     */
    public function restockReturnedToOrigin(Product $product, ?int $orderItemId, int $quantityPieces): array
    {
        if ($quantityPieces <= 0) {
            return [];
        }

        $this->ensureProductRows($product);
        $remaining = $quantityPieces;
        $breakdown = [];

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
                $capacity = (int) $allocation->quantity_pieces - (int) $allocation->returned_pieces;
                if ($capacity <= 0) {
                    continue;
                }
                $take = min($remaining, $capacity);
                $allocation->returned_pieces = (int) $allocation->returned_pieces + $take;
                $allocation->save();

                $this->addQuantityToLocation($product, (int) $allocation->stock_location_id, $take);
                $breakdown[] = [
                    'stock_location_id' => (int) $allocation->stock_location_id,
                    'quantity_pieces' => $take,
                ];
                $remaining -= $take;
            }
        }

        if ($remaining > 0) {
            $storeLocation = $this->ensureStoreLocation((int) $product->store_id);
            $this->addQuantityToLocation($product, (int) $storeLocation->id, $remaining);
            $breakdown[] = [
                'stock_location_id' => (int) $storeLocation->id,
                'quantity_pieces' => $remaining,
            ];
        }

        return $breakdown;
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
                'quantity_pieces' => $quantity,
                'reserved_pieces' => $reserved,
                'held_pieces' => $held,
                'available_pieces' => max(0, $quantity - $reserved - $held),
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
