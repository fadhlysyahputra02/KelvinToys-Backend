<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gudang luar (external warehouse) di dalam satu store.
 *
 * Desain backward-compatible:
 * - `products.sellable_stock` / `reserved_stock` tetap menjadi TOTAL
 *   agregat semua lokasi, sehingga endpoint, laporan, dan frontend lama
 *   tetap membaca angka yang sama.
 * - Rincian per lokasi disimpan di `product_stock_locations`
 *   (quantity_pieces = stok fisik layak jual di lokasi itu,
 *   reserved_pieces = bagian yang sudah ter-reservasi pesanan confirmed).
 *   Invarian: SUM(quantity_pieces) = products.sellable_stock dan
 *   SUM(reserved_pieces) = products.reserved_stock.
 * - Setiap store mendapat satu lokasi bawaan type=store; seluruh stok
 *   lama dipindah ke lokasi itu. Gudang luar adalah baris type=external
 *   tambahan pada store yang sama (boleh lebih dari satu).
 * - Alokasi pesanan/hold per lokasi dicatat di
 *   `order_item_stock_allocations` (status held/reserved/consumed/
 *   released/expired) agar cancel/expire/retur kembali ke lokasi asal.
 *   Reservasi confirmed, penjualan finalized, dan hold aktif yang sudah
 *   ada sebelum migrasi dialokasikan ke lokasi store.
 * - Checklist gudang menjadi satu per (order, lokasi ambil).
 * - `product_id` pada tabel riwayat menjadi nullable + nullOnDelete dan
 *   dilengkapi snapshot kode/nama, supaya barang bisa di-hard-delete
 *   permanen meski punya riwayat transaksi; riwayat/invoice/retur tetap
 *   terbaca dari snapshot-nya.
 *
 * Resumable: DDL MySQL implicit-commit per statement, jadi kegagalan di
 * tengah (mis. drop index unik checklist yang masih dipakai FK order_id,
 * SQLSTATE 1553) meninggalkan keadaan parsial dan migrasi belum tercatat.
 * Setiap langkah di bawah dijaga hasTable/hasColumn/hasIndex/cek FK dan
 * backfill-nya idempoten, sehingga `migrate` ulang dari keadaan parsial
 * mana pun melanjutkan sisa langkah tanpa mengulang yang sudah jalan.
 */
return new class extends Migration
{
    /**
     * Tabel riwayat yang FK product_id-nya dilonggarkan menjadi
     * nullable + nullOnDelete.
     *
     * @var list<string>
     */
    private array $historyTables = [
        'order_items',
        'sale_items',
        'stock_reservations',
        'stock_holds',
        'stock_movements',
        'stock_receipt_items',
        'stock_operations',
        'product_cost_histories',
        'sales_return_items',
        'sales_return_inspection_items',
        'warehouse_checklist_items',
    ];

    /**
     * Tabel riwayat yang belum punya snapshot kode/nama barang.
     *
     * @var list<string>
     */
    private array $snapshotTables = [
        'stock_movements',
        'stock_receipt_items',
        'stock_operations',
        'product_cost_histories',
        'stock_reservations',
        'stock_holds',
        'sales_return_inspection_items',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('stock_locations')) {
            Schema::create('stock_locations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->string('type', 16)->index();
                $table->string('name');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['store_id', 'type', 'name'], 'stock_locations_store_type_name_unique');
                $table->index(['store_id', 'type', 'id'], 'stock_locations_store_type_id_idx');
            });
        }

        if (! Schema::hasTable('product_stock_locations')) {
            Schema::create('product_stock_locations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
                $table->bigInteger('quantity_pieces')->default(0);
                $table->bigInteger('reserved_pieces')->default(0);
                $table->timestamps();

                $table->unique(['product_id', 'stock_location_id'], 'product_stock_locations_product_location_unique');
                $table->index(['store_id', 'stock_location_id'], 'product_stock_locations_store_location_idx');
            });
        }

        if (! Schema::hasTable('order_item_stock_allocations')) {
            Schema::create('order_item_stock_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
                // Baris pesanan bisa diganti saat revisi; alokasi lama tetap
                // tercatat sebagai riwayat dengan order_item_id null.
                $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
                $table->foreignId('stock_hold_id')->nullable()->constrained('stock_holds')->nullOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->foreignId('stock_location_id')->constrained('stock_locations')->restrictOnDelete();
                $table->string('item_code_snapshot', 64);
                $table->string('product_name_snapshot');
                $table->string('location_name_snapshot');
                $table->string('location_type_snapshot', 16);
                $table->unsignedBigInteger('quantity_pieces');
                $table->unsignedBigInteger('returned_pieces')->default(0);
                $table->string('status', 24)->index();
                $table->timestamps();

                $table->index(['order_id', 'status'], 'allocations_order_status_idx');
                $table->index(['product_id', 'status'], 'allocations_product_status_idx');
                $table->index(['stock_location_id', 'status'], 'allocations_location_status_idx');
            });
        }

        if (! Schema::hasColumn('users', 'stock_location_id')) {
            Schema::table('users', function (Blueprint $table) {
                // Role admin_gudang terikat satu gudang luar. nullOnDelete:
                // gudang luar boleh dihapus bila tidak ada user aktif; user
                // nonaktif yang tertinggal kehilangan ikatan lokasinya dan
                // wajib diikat ulang sebelum diaktifkan kembali.
                $table->foreignId('stock_location_id')
                    ->nullable()
                    ->after('store_id')
                    ->constrained('stock_locations')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('warehouse_checklists', 'stock_location_id')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->foreignId('stock_location_id')
                    ->nullable()
                    ->after('order_id')
                    ->constrained('stock_locations')
                    ->restrictOnDelete();
            });
        }

        foreach (['stock_movements', 'stock_receipt_items', 'stock_operations'] as $tableName) {
            if (Schema::hasColumn($tableName, 'stock_location_id')) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('stock_location_id')
                    ->nullable()
                    ->constrained('stock_locations')
                    ->nullOnDelete();
            });
        }

        foreach ($this->snapshotTables as $tableName) {
            if (! Schema::hasColumn($tableName, 'item_code_snapshot')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('item_code_snapshot', 64)->nullable();
                });
            }
            if (! Schema::hasColumn($tableName, 'product_name_snapshot')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('product_name_snapshot')->nullable();
                });
            }
        }

        $this->backfillLocationsAndStock();
        $this->backfillAllocations();
        $this->backfillSnapshots();

        // Checklist lama (satu per pesanan) menjadi checklist lokasi
        // store; setelah ini satu pesanan boleh punya checklist per
        // lokasi ambil.
        DB::table('warehouse_checklists')
            ->whereNull('stock_location_id')
            ->update([
                'stock_location_id' => DB::raw(
                    '(SELECT id FROM stock_locations WHERE stock_locations.store_id = warehouse_checklists.store_id AND stock_locations.type = \'store\' ORDER BY id LIMIT 1)'
                ),
            ]);

        // MySQL: FK order_id memakai index unik lama sebagai index
        // pendukungnya, jadi dropUnique langsung gagal SQLSTATE 1553
        // (index needed in a foreign key constraint). Tambah index
        // biasa order_id DULU sebagai pengganti pendukung FK, baru
        // drop unik lama, lalu tambah unik (order, lokasi). Index
        // biasa itu dipertahankan: FK tetap membutuhkannya setelah
        // unik lama hilang, dan down() memakainya juga.
        if (! Schema::hasIndex('warehouse_checklists', 'warehouse_checklists_order_idx')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->index('order_id', 'warehouse_checklists_order_idx');
            });
        }
        if (Schema::hasIndex('warehouse_checklists', 'warehouse_checklists_order_unique')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->dropUnique('warehouse_checklists_order_unique');
            });
        }
        if (! Schema::hasIndex('warehouse_checklists', 'warehouse_checklists_order_location_unique')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->unique(['order_id', 'stock_location_id'], 'warehouse_checklists_order_location_unique');
            });
        }

        foreach ($this->historyTables as $tableName) {
            $this->relaxProductForeignKey($tableName);
        }
    }

    /**
     * Longgarkan FK product_id tabel riwayat menjadi nullable +
     * nullOnDelete. Resumable: FK yang sudah nullOnDelete dibiarkan,
     * FK yang hilang (gagal di antara drop dan add) langsung ditambah,
     * FK lama di-drop dulu sebelum kolom diubah.
     */
    private function relaxProductForeignKey(string $tableName): void
    {
        $foreignKey = collect(Schema::getForeignKeys($tableName))
            ->first(fn (array $fk): bool => $fk['columns'] === ['product_id']
                && $fk['foreign_table'] === 'products');

        if ($foreignKey !== null
            && strtolower((string) $foreignKey['on_delete']) === 'set null') {
            return;
        }

        if ($foreignKey !== null) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['product_id']);
            });
        }
        Schema::table($tableName, function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
        });
        Schema::table($tableName, function (Blueprint $table) {
            $table->foreign('product_id')
                ->references('id')
                ->on('products')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Perhatian: down hanya aman bila belum ada barang yang
        // di-hard-delete (product_id riwayat sudah null) dan belum ada
        // checklist lebih dari satu lokasi per pesanan.
        foreach ($this->historyTables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            if (Schema::hasForeignKey($tableName, ['product_id'])) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropForeign(['product_id']);
                });
            }
            Schema::table($tableName, function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable(false)->change();
            });
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreign('product_id')
                    ->references('id')
                    ->on('products')
                    ->restrictOnDelete();
            });
        }

        if (Schema::hasTable('warehouse_checklists')) {
            // Index biasa warehouse_checklists_order_idx dari up()
            // dipertahankan sebagai pendukung FK order_id selama
            // unik (order, lokasi) di-drop dan unik order_id dibuat.
            if (Schema::hasIndex('warehouse_checklists', 'warehouse_checklists_order_location_unique')) {
                Schema::table('warehouse_checklists', function (Blueprint $table) {
                    $table->dropUnique('warehouse_checklists_order_location_unique');
                });
            }
            if (! Schema::hasIndex('warehouse_checklists', 'warehouse_checklists_order_unique')) {
                Schema::table('warehouse_checklists', function (Blueprint $table) {
                    $table->unique('order_id', 'warehouse_checklists_order_unique');
                });
            }
            if (Schema::hasColumn('warehouse_checklists', 'stock_location_id')) {
                Schema::table('warehouse_checklists', function (Blueprint $table) {
                    $table->dropConstrainedForeignId('stock_location_id');
                });
            }
        }

        foreach ($this->snapshotTables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            $columns = array_values(array_filter(
                ['item_code_snapshot', 'product_name_snapshot'],
                fn (string $column): bool => Schema::hasColumn($tableName, $column),
            ));
            if ($columns !== []) {
                Schema::table($tableName, function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }

        foreach (['stock_movements', 'stock_receipt_items', 'stock_operations'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'stock_location_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('stock_location_id');
                });
            }
        }

        if (Schema::hasColumn('users', 'stock_location_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('stock_location_id');
            });
        }

        Schema::dropIfExists('order_item_stock_allocations');
        Schema::dropIfExists('product_stock_locations');
        Schema::dropIfExists('stock_locations');
    }

    private function backfillLocationsAndStock(): void
    {
        $now = now();

        foreach (DB::table('stores')->orderBy('id')->pluck('id') as $storeId) {
            $exists = DB::table('stock_locations')
                ->where('store_id', $storeId)
                ->where('type', 'store')
                ->exists();

            if (! $exists) {
                DB::table('stock_locations')->insert([
                    'store_id' => $storeId,
                    'type' => 'store',
                    'name' => 'Store',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $storeLocationByStore = DB::table('stock_locations')
            ->where('type', 'store')
            ->orderBy('id')
            ->pluck('id', 'store_id');

        DB::table('products')
            ->orderBy('id')
            ->chunkById(500, function ($products) use ($storeLocationByStore, $now): void {
                $rows = [];
                foreach ($products as $product) {
                    $locationId = $storeLocationByStore[$product->store_id] ?? null;
                    if ($locationId === null) {
                        continue;
                    }
                    $rows[] = [
                        'store_id' => $product->store_id,
                        'product_id' => $product->id,
                        'stock_location_id' => $locationId,
                        'quantity_pieces' => (int) $product->sellable_stock,
                        'reserved_pieces' => (int) $product->reserved_stock,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($rows !== []) {
                    DB::table('product_stock_locations')->insertOrIgnore($rows);
                }
            });
    }

    private function backfillAllocations(): void
    {
        $now = now();
        $storeLocationByStore = DB::table('stock_locations')
            ->where('type', 'store')
            ->orderBy('id')
            ->pluck('id', 'store_id');

        // Pesanan confirmed (stok ter-reservasi) dan finalized (stok
        // sudah keluar, alokasi consumed untuk tujuan retur) yang ada
        // sebelum migrasi seluruhnya berasal dari lokasi store.
        $orderItems = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', ['confirmed', 'finalized'])
            ->whereNotNull('order_items.product_id')
            ->select([
                'order_items.id as order_item_id',
                'order_items.store_id',
                'order_items.order_id',
                'order_items.product_id',
                'order_items.item_code_snapshot',
                'order_items.product_name_snapshot',
                'order_items.total_pieces',
                'orders.status as order_status',
            ])
            ->orderBy('order_items.id')
            ->get();

        // Resumable: baris pesanan/hold yang alokasi backfill-nya
        // sudah ter-insert pada percobaan sebelumnya dilewati, bukan
        // diduplikasi.
        $allocatedOrderItemIds = DB::table('order_item_stock_allocations')
            ->whereNotNull('order_item_id')
            ->pluck('order_item_id')
            ->flip();
        $allocatedHoldIds = DB::table('order_item_stock_allocations')
            ->whereNotNull('stock_hold_id')
            ->pluck('stock_hold_id')
            ->flip();

        foreach ($orderItems->chunk(500) as $chunk) {
            $rows = [];
            foreach ($chunk as $item) {
                $locationId = $storeLocationByStore[$item->store_id] ?? null;
                if ($locationId === null || (int) $item->total_pieces <= 0
                    || $allocatedOrderItemIds->has($item->order_item_id)) {
                    continue;
                }
                $rows[] = [
                    'store_id' => $item->store_id,
                    'order_id' => $item->order_id,
                    'order_item_id' => $item->order_item_id,
                    'stock_hold_id' => null,
                    'product_id' => $item->product_id,
                    'stock_location_id' => $locationId,
                    'item_code_snapshot' => $item->item_code_snapshot,
                    'product_name_snapshot' => $item->product_name_snapshot,
                    'location_name_snapshot' => 'Store',
                    'location_type_snapshot' => 'store',
                    'quantity_pieces' => (int) $item->total_pieces,
                    'returned_pieces' => 0,
                    'status' => $item->order_status === 'finalized' ? 'consumed' : 'reserved',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                DB::table('order_item_stock_allocations')->insert($rows);
            }
        }

        // Hold draft yang masih aktif juga berasal dari lokasi store.
        $holds = DB::table('stock_holds')
            ->join('products', 'products.id', '=', 'stock_holds.product_id')
            ->where('stock_holds.status', 'active')
            ->where('stock_holds.expires_at', '>', $now)
            ->select([
                'stock_holds.id as hold_id',
                'stock_holds.store_id',
                'stock_holds.order_id',
                'stock_holds.order_item_id',
                'stock_holds.product_id',
                'stock_holds.held_pieces',
                'products.item_code',
                'products.name as product_name',
            ])
            ->orderBy('stock_holds.id')
            ->get();

        foreach ($holds->chunk(500) as $chunk) {
            $rows = [];
            foreach ($chunk as $hold) {
                $locationId = $storeLocationByStore[$hold->store_id] ?? null;
                if ($locationId === null || (int) $hold->held_pieces <= 0
                    || $allocatedHoldIds->has($hold->hold_id)) {
                    continue;
                }
                $rows[] = [
                    'store_id' => $hold->store_id,
                    'order_id' => $hold->order_id,
                    'order_item_id' => $hold->order_item_id,
                    'stock_hold_id' => $hold->hold_id,
                    'product_id' => $hold->product_id,
                    'stock_location_id' => $locationId,
                    'item_code_snapshot' => $hold->item_code,
                    'product_name_snapshot' => $hold->product_name,
                    'location_name_snapshot' => 'Store',
                    'location_type_snapshot' => 'store',
                    'quantity_pieces' => (int) $hold->held_pieces,
                    'returned_pieces' => 0,
                    'status' => 'held',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                DB::table('order_item_stock_allocations')->insert($rows);
            }
        }
    }

    private function backfillSnapshots(): void
    {
        foreach ($this->snapshotTables as $tableName) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement(
                    "UPDATE `{$tableName}` JOIN `products` ON `products`.`id` = `{$tableName}`.`product_id` "
                    ."SET `{$tableName}`.`item_code_snapshot` = `products`.`item_code`, "
                    ."`{$tableName}`.`product_name_snapshot` = `products`.`name` "
                    ."WHERE `{$tableName}`.`item_code_snapshot` IS NULL"
                );
            } else {
                DB::statement(
                    "UPDATE \"{$tableName}\" SET "
                    .'item_code_snapshot = (SELECT item_code FROM products WHERE products.id = "'.$tableName.'".product_id), '
                    .'product_name_snapshot = (SELECT name FROM products WHERE products.id = "'.$tableName.'".product_id) '
                    .'WHERE item_code_snapshot IS NULL AND product_id IS NOT NULL'
                );
            }
        }
    }
};
