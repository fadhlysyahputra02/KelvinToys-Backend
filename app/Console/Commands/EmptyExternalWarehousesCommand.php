<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmptyExternalWarehousesCommand extends Command
{
    protected $signature = 'app:empty-external-warehouses
                            {--store= : Batasi ke ID toko tertentu (default semua toko)}
                            {--dry-run : Tampilkan ringkasan tanpa mengubah data}
                            {--force : Jalankan tanpa konfirmasi interaktif}';

    protected $description = 'Kosongkan stok semua gudang luar saja; lokasi Store, gudang, dan akun tetap.';

    public function handle(): int
    {
        $storeOption = $this->option('store');
        $storeId = null;
        if ($storeOption !== null && $storeOption !== '') {
            if (! ctype_digit((string) $storeOption) || (int) $storeOption < 1) {
                $this->error('--store harus berupa ID toko angka positif.');

                return self::FAILURE;
            }
            $storeId = (int) $storeOption;
            if (! Store::query()->whereKey($storeId)->exists()) {
                $this->error("Toko ID {$storeId} tidak ditemukan.");

                return self::FAILURE;
            }
        }

        $summary = $this->summary($storeId);
        $this->info('Ringkasan stok gudang luar yang akan dikosongkan:');
        if ($summary === []) {
            $this->line('Tidak ada gudang luar pada cakupan ini.');
        } else {
            $this->table(
                ['Toko', 'Gudang Luar', 'Item', 'Qty (pcs)'],
                array_map(fn (array $row): array => [
                    "#{$row['store_id']} {$row['store_name']}",
                    "#{$row['location_id']} {$row['location_name']}",
                    (string) $row['item_count'],
                    (string) $row['quantity'],
                ], $summary)
            );
        }
        $this->line('Lokasi Store tidak disentuh. Gudang dan akun tetap.');

        $blockers = $this->blockers($storeId);
        foreach ($blockers as $storeBlockers) {
            foreach ($storeBlockers as $blocker) {
                $this->warn($blocker);
            }
        }

        if ((bool) $this->option('dry-run')) {
            $this->comment('MODE DRY-RUN: Tidak ada data yang diubah.');

            return $blockers === [] ? self::SUCCESS : self::FAILURE;
        }

        if (! (bool) $this->option('force')) {
            if (! $this->confirm('Kosongkan stok gudang luar sesuai ringkasan di atas?', false)) {
                $this->comment('Dibatalkan. Tidak ada data yang diubah.');

                return self::SUCCESS;
            }
        }

        $storeIds = $storeId !== null
            ? [$storeId]
            : Store::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $failed = false;
        foreach ($storeIds as $id) {
            if (isset($blockers[$id])) {
                $failed = true;
                $this->error("Toko #{$id} dilewati: ada reservasi/transfer aktif yang mengunci stok gudang luar.");

                continue;
            }

            $result = DB::transaction(function () use ($id): ?array {
                // Kunci baris lokasi + stok agar pemeriksaan reservasi dan
                // pengosongan atomik per toko.
                $locations = StockLocation::withoutGlobalScopes()
                    ->where('store_id', $id)
                    ->where('type', StockLocation::TYPE_EXTERNAL)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                if ($locations->isEmpty()) {
                    return ['items' => 0, 'quantity' => 0];
                }

                $rows = ProductStockLocation::withoutGlobalScopes()
                    ->where('store_id', $id)
                    ->whereIn('stock_location_id', $locations->pluck('id'))
                    ->orderBy('stock_location_id')
                    ->orderBy('product_id')
                    ->lockForUpdate()
                    ->get();

                if ($this->blockers($id) !== []) {
                    return null;
                }

                $locationById = $locations->keyBy('id');
                // stock_movements.actor_id NOT NULL: pelaku CLI dicatat
                // sebagai administrator pertama toko (notes menyebut CLI).
                $actorId = User::withoutGlobalScopes()
                    ->where('store_id', $id)
                    ->orderByRaw("CASE WHEN role = 'administrator' THEN 0 ELSE 1 END")
                    ->orderBy('id')
                    ->value('id');
                $productIds = $rows->pluck('product_id')->unique()->values();
                $products = Product::withoutGlobalScopes()->withTrashed()
                    ->whereIn('id', $productIds)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                // Saldo agregat sebelum, per produk, untuk log pergerakan.
                $aggregateBefore = [];
                foreach ($productIds as $productId) {
                    $aggregateBefore[(int) $productId] = (int) ProductStockLocation::withoutGlobalScopes()
                        ->where('product_id', $productId)
                        ->sum('quantity_pieces');
                }

                $removedByProduct = [];
                $auditItems = [];
                foreach ($rows as $row) {
                    $qty = (int) $row->quantity_pieces;
                    if ($qty <= 0) {
                        continue;
                    }
                    $product = $products->get($row->product_id);
                    $location = $locationById->get($row->stock_location_id);
                    $removedByProduct[(int) $row->product_id] = ($removedByProduct[(int) $row->product_id] ?? 0) + $qty;
                    $auditItems[] = [
                        'product_id' => (int) $row->product_id,
                        'item_code' => $product?->item_code,
                        'product_name' => $product?->name,
                        'stock_location_id' => (int) $row->stock_location_id,
                        'warehouse_name' => $location?->name,
                        'quantity_pieces' => $qty,
                    ];
                }

                ProductStockLocation::withoutGlobalScopes()
                    ->where('store_id', $id)
                    ->whereIn('stock_location_id', $locations->pluck('id'))
                    ->delete();

                // Log pergerakan per gudang/item (qty > 0), saldo agregat
                // berjalan agar narasi riwayat tetap masuk akal.
                $runningAggregate = $aggregateBefore;
                foreach ($rows as $row) {
                    $qty = (int) $row->quantity_pieces;
                    if ($qty <= 0) {
                        continue;
                    }
                    $product = $products->get($row->product_id);
                    $location = $locationById->get($row->stock_location_id);
                    $before = $runningAggregate[(int) $row->product_id] ?? 0;
                    $after = $before - $qty;
                    $runningAggregate[(int) $row->product_id] = $after;

                    StockMovement::withoutGlobalScopes()->create([
                        'store_id' => $id,
                        'product_id' => (int) $row->product_id,
                        'stock_location_id' => (int) $row->stock_location_id,
                        'from_stock_location_id' => (int) $row->stock_location_id,
                        'item_code_snapshot' => $product?->item_code,
                        'product_name_snapshot' => $product?->name,
                        'stock_bucket' => StockMovement::BUCKET_SELLABLE,
                        'movement_type' => 'external_warehouse_emptied',
                        'quantity_delta' => -$qty,
                        'balance_before' => $before,
                        'balance_after' => $after,
                        'location_balance_before' => $qty,
                        'location_balance_after' => 0,
                        'reserved_before' => 0,
                        'reserved_after' => 0,
                        'reference_type' => 'empty_external_warehouses_cli',
                        'reference_id' => $id,
                        'actor_id' => $actorId,
                        'notes' => "CLI mengosongkan stok gudang luar {$location?->name}: {$qty} pcs {$product?->name} dihapus, sisa gudang ini 0 pcs.",
                    ]);
                }

                // Hitung ulang stok agregat produk terdampak dari semua lokasi.
                foreach ($productIds as $productId) {
                    $totals = ProductStockLocation::withoutGlobalScopes()
                        ->where('product_id', $productId)
                        ->selectRaw('COALESCE(SUM(quantity_pieces),0) as qty, COALESCE(SUM(reserved_pieces),0) as reserved')
                        ->first();
                    Product::withoutGlobalScopes()->withTrashed()
                        ->whereKey($productId)
                        ->update([
                            'sellable_stock' => (int) ($totals->qty ?? 0),
                            'reserved_stock' => (int) ($totals->reserved ?? 0),
                            'inventory_revision' => DB::raw('inventory_revision + 1'),
                        ]);
                }

                AuditLog::withoutGlobalScopes()->create([
                    'store_id' => $id,
                    'actor_id' => $actorId,
                    'target_type' => 'external_warehouses',
                    'entity_id' => $id,
                    'action' => 'external_warehouses.emptied',
                    'changes' => [
                        'source' => 'cli:app:empty-external-warehouses',
                        'warehouses' => $locations->map(fn (StockLocation $l): array => [
                            'id' => (int) $l->id,
                            'name' => $l->name,
                        ])->all(),
                        'items' => $auditItems,
                        'total_quantity_pieces' => array_sum($removedByProduct),
                    ],
                ]);

                return [
                    'items' => count($auditItems),
                    'quantity' => array_sum($removedByProduct),
                ];
            });

            if ($result === null) {
                $failed = true;
                $this->error("Toko #{$id} dibatalkan: reservasi/transfer aktif muncul saat pengosongan.");

                continue;
            }

            $this->info("Toko #{$id}: {$result['items']} item, {$result['quantity']} pcs stok gudang luar dikosongkan.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<array{store_id:int,store_name:string,location_id:int,location_name:string,item_count:int,quantity:int}>
     */
    private function summary(?int $storeId): array
    {
        return DB::table('stock_locations')
            ->join('stores', 'stores.id', '=', 'stock_locations.store_id')
            ->leftJoin('product_stock_locations', function ($join): void {
                $join->on('product_stock_locations.stock_location_id', '=', 'stock_locations.id')
                    ->where('product_stock_locations.quantity_pieces', '>', 0);
            })
            ->where('stock_locations.type', StockLocation::TYPE_EXTERNAL)
            ->when($storeId !== null, fn ($q) => $q->where('stock_locations.store_id', $storeId))
            ->groupBy('stock_locations.store_id', 'stores.name', 'stock_locations.id', 'stock_locations.name')
            ->orderBy('stock_locations.store_id')
            ->orderBy('stock_locations.id')
            ->selectRaw('stock_locations.store_id, stores.name as store_name, stock_locations.id as location_id, stock_locations.name as location_name, COUNT(product_stock_locations.id) as item_count, COALESCE(SUM(product_stock_locations.quantity_pieces),0) as quantity')
            ->get()
            ->map(fn ($row): array => [
                'store_id' => (int) $row->store_id,
                'store_name' => (string) $row->store_name,
                'location_id' => (int) $row->location_id,
                'location_name' => (string) $row->location_name,
                'item_count' => (int) $row->item_count,
                'quantity' => (int) $row->quantity,
            ])
            ->all();
    }

    /**
     * Alasan penolakan per toko: reservasi pesanan, hold aktif, reservasi
     * transfer, transfer antar gudang belum selesai, atau permintaan
     * pindah lama yang masih menunggu, yang mengunci gudang luar.
     *
     * @return array<int, list<string>>
     */
    private function blockers(?int $storeId): array
    {
        $external = DB::table('stock_locations')
            ->where('type', StockLocation::TYPE_EXTERNAL)
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->pluck('store_id', 'id');
        if ($external->isEmpty()) {
            return [];
        }
        $locationIds = $external->keys()->all();
        $blockers = [];
        $add = function (int $locationId, string $message) use (&$blockers, $external): void {
            $sid = (int) $external->get($locationId);
            $blockers[$sid][] = $message;
        };

        $reserved = DB::table('product_stock_locations')
            ->whereIn('stock_location_id', $locationIds)
            ->where(fn ($q) => $q->where('reserved_pieces', '>', 0)
                ->when(Schema::hasColumn('product_stock_locations', 'transfer_reserved_pieces'),
                    fn ($q) => $q->orWhere('transfer_reserved_pieces', '>', 0)))
            ->get(['stock_location_id', 'product_id', 'reserved_pieces']);
        foreach ($reserved as $row) {
            $add((int) $row->stock_location_id,
                "DITOLAK toko #{$external->get($row->stock_location_id)}: produk #{$row->product_id} di gudang luar #{$row->stock_location_id} masih ter-reservasi pesanan/transfer.");
        }

        if (Schema::hasTable('order_item_stock_allocations') && Schema::hasTable('stock_holds')) {
            $held = DB::table('order_item_stock_allocations')
                ->join('stock_holds', 'stock_holds.id', '=', 'order_item_stock_allocations.stock_hold_id')
                ->whereIn('order_item_stock_allocations.stock_location_id', $locationIds)
                ->where('order_item_stock_allocations.status', 'held')
                ->where('stock_holds.status', 'active')
                ->where('stock_holds.expires_at', '>', now())
                ->get(['order_item_stock_allocations.stock_location_id', 'order_item_stock_allocations.order_id']);
            foreach ($held as $row) {
                $add((int) $row->stock_location_id,
                    "DITOLAK toko #{$external->get($row->stock_location_id)}: hold aktif pesanan #{$row->order_id} mengunci stok gudang luar #{$row->stock_location_id}.");
            }
        }

        if (Schema::hasTable('stock_transfer_orders')) {
            $transfers = DB::table('stock_transfer_orders')
                ->whereIn('status', ['awaiting_handover', 'awaiting_receipt'])
                ->where(fn ($q) => $q->whereIn('from_stock_location_id', $locationIds)
                    ->orWhereIn('to_stock_location_id', $locationIds))
                ->get(['id', 'store_id', 'status', 'from_stock_location_id', 'to_stock_location_id']);
            foreach ($transfers as $row) {
                $locationId = in_array((int) $row->from_stock_location_id, $locationIds, true)
                    ? (int) $row->from_stock_location_id
                    : (int) $row->to_stock_location_id;
                $add($locationId,
                    "DITOLAK toko #{$row->store_id}: transfer antar gudang #{$row->id} masih {$row->status}.");
            }
        }

        if (Schema::hasTable('warehouse_transfer_requests')) {
            $requests = DB::table('warehouse_transfer_requests')
                ->where('status', 'pending')
                ->whereIn('from_stock_location_id', $locationIds)
                ->get(['id', 'store_id', 'from_stock_location_id']);
            foreach ($requests as $row) {
                $add((int) $row->from_stock_location_id,
                    "DITOLAK toko #{$row->store_id}: permintaan pindah stok #{$row->id} masih menunggu persetujuan.");
            }
        }

        return $blockers;
    }
}
