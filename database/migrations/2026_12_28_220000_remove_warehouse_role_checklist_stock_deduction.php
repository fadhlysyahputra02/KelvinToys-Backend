<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hapus role gudang lama (`warehouse`) dan pindahkan pengurangan stok
 * fisik dari finalisasi ke checklist lokasi yang lengkap.
 *
 * Keputusan bisnis:
 * - Role yang tersisa hanya `administrator` (admin utama),
 *   `admin_gudang`, dan `sales`. Checklist akses karyawan hanya
 *   Sales dan Admin Gudang.
 * - Akun gudang lama (role/access `warehouse`, termasuk akun
 *   multi-akses) diubah menjadi `admin_gudang`. Bila store-nya punya
 *   gudang luar aktif, akun diikat ke gudang luar aktif pertama
 *   (id terkecil); bila belum ada, akun tetap `admin_gudang` belum
 *   terikat (`stock_location_id` null) dan tidak bisa checklist/stok
 *   sampai admin utama menugaskannya lewat endpoint karyawan.
 *   Akun multi-akses mempertahankan akses lain (mis. sales).
 * - Stok fisik tiap lokasi hanya berkurang setelah checklist lokasi
 *   itu lengkap. `deducted_pieces` pada alokasi mencatat qty yang
 *   sudah benar-benar berkurang; `return_offset_pieces` mencatat qty
 *   retur sellable yang kembali sebelum checklist lengkap (reservasi
 *   dilepas, stok fisik tidak ditambah, dan checklist tidak lagi
 *   mengurangi bagian itu). Keduanya membuat pengurangan tepat
 *   sekali (idempoten) walau checklist dibuka lagi/diselesaikan ulang
 *   dan walau finalisasi/invoice terjadi sebelum atau sesudahnya.
 * - Alokasi `consumed` lama (finalisasi sebelum migrasi ini, stok
 *   sudah berkurang cara lama) di-backfill `deducted_pieces` penuh
 *   agar checklist yang diselesaikan setelah migrasi tidak mengurangi
 *   stok untuk kedua kalinya.
 * - `stock_movements` dilengkapi asal/tujuan lokasi dan saldo lokasi
 *   sebelum/sesudah + saldo reservasi sebelum/sesudah, dan transfer
 *   store -> gudang luar dicatat di `stock_transfers`.
 *
 * Resumable MySQL/SQLite: DDL MySQL implicit-commit per statement,
 * jadi setiap langkah dijaga hasTable/hasColumn/hasIndex/cek FK dan
 * konversi akun/backfill-nya idempoten. Urutan konversi akun disengaja:
 * ikatan lokasi diisi selagi penanda `warehouse` masih ada, baru pivot
 * dan role diubah; kegagalan di tengah menyisakan penanda sehingga
 * `migrate` ulang melanjutkan akun yang sama. Index pendukung FK
 * ditambah sebelum index/FK lama disentuh (pelajaran SQLSTATE 1553).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addAllocationDeductionColumns();
        $this->addChecklistDeductionColumns();
        $this->addMovementLogColumns();
        $this->createStockTransfersTable();
        $this->convertWarehouseAccounts();
        $this->backfillConsumedAllocationsAsDeducted();
    }

    public function down(): void
    {
        // Konversi akun warehouse -> admin_gudang TIDAK dibalik:
        // setelah konversi tidak bisa dibedakan mana akun gudang lama
        // dan mana admin_gudang asli. Rollback hanya membuang struktur
        // baru; role/access hasil konversi tetap admin_gudang.
        Schema::dropIfExists('stock_transfers');

        if (Schema::hasTable('stock_movements')) {
            foreach (['from_stock_location_id', 'to_stock_location_id'] as $column) {
                if (Schema::hasForeignKey('stock_movements', [$column])) {
                    Schema::table('stock_movements', function (Blueprint $table) use ($column) {
                        $table->dropForeign([$column]);
                    });
                }
            }
            $columns = array_values(array_filter(
                [
                    'from_stock_location_id',
                    'to_stock_location_id',
                    'location_balance_before',
                    'location_balance_after',
                    'reserved_before',
                    'reserved_after',
                ],
                fn (string $column): bool => Schema::hasColumn('stock_movements', $column),
            ));
            if ($columns !== []) {
                Schema::table('stock_movements', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }

        if (Schema::hasTable('warehouse_checklists')) {
            if (Schema::hasForeignKey('warehouse_checklists', ['stock_deducted_by'])) {
                Schema::table('warehouse_checklists', function (Blueprint $table) {
                    $table->dropForeign(['stock_deducted_by']);
                });
            }
            $columns = array_values(array_filter(
                ['stock_deducted_at', 'stock_deducted_by'],
                fn (string $column): bool => Schema::hasColumn('warehouse_checklists', $column),
            ));
            if ($columns !== []) {
                Schema::table('warehouse_checklists', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }

        if (Schema::hasTable('order_item_stock_allocations')) {
            if (Schema::hasForeignKey('order_item_stock_allocations', ['deducted_by'])) {
                Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                    $table->dropForeign(['deducted_by']);
                });
            }
            $columns = array_values(array_filter(
                ['deducted_pieces', 'return_offset_pieces', 'deducted_at', 'deducted_by'],
                fn (string $column): bool => Schema::hasColumn('order_item_stock_allocations', $column),
            ));
            if ($columns !== []) {
                Schema::table('order_item_stock_allocations', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }
    }

    private function addAllocationDeductionColumns(): void
    {
        if (! Schema::hasColumn('order_item_stock_allocations', 'deducted_pieces')) {
            Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                $table->unsignedBigInteger('deducted_pieces')->default(0)->after('returned_pieces');
            });
        }
        if (! Schema::hasColumn('order_item_stock_allocations', 'return_offset_pieces')) {
            Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                $table->unsignedBigInteger('return_offset_pieces')->default(0)->after('deducted_pieces');
            });
        }
        if (! Schema::hasColumn('order_item_stock_allocations', 'deducted_at')) {
            Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                $table->timestamp('deducted_at')->nullable()->after('return_offset_pieces');
            });
        }
        if (! Schema::hasColumn('order_item_stock_allocations', 'deducted_by')) {
            Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                $table->unsignedBigInteger('deducted_by')->nullable()->after('deducted_at');
            });
        }
        // Index biasa dulu sebagai pendukung FK, baru FK-nya (MySQL).
        if (! Schema::hasIndex('order_item_stock_allocations', 'allocations_deducted_by_idx')) {
            Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                $table->index('deducted_by', 'allocations_deducted_by_idx');
            });
        }
        if (! Schema::hasForeignKey('order_item_stock_allocations', ['deducted_by'])) {
            Schema::table('order_item_stock_allocations', function (Blueprint $table) {
                $table->foreign('deducted_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    private function addChecklistDeductionColumns(): void
    {
        if (! Schema::hasColumn('warehouse_checklists', 'stock_deducted_at')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->timestamp('stock_deducted_at')->nullable()->after('completed_at');
            });
        }
        if (! Schema::hasColumn('warehouse_checklists', 'stock_deducted_by')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->unsignedBigInteger('stock_deducted_by')->nullable()->after('stock_deducted_at');
            });
        }
        if (! Schema::hasIndex('warehouse_checklists', 'warehouse_checklists_deducted_by_idx')) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->index('stock_deducted_by', 'warehouse_checklists_deducted_by_idx');
            });
        }
        if (! Schema::hasForeignKey('warehouse_checklists', ['stock_deducted_by'])) {
            Schema::table('warehouse_checklists', function (Blueprint $table) {
                $table->foreign('stock_deducted_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    private function addMovementLogColumns(): void
    {
        foreach (['from_stock_location_id', 'to_stock_location_id'] as $column) {
            if (! Schema::hasColumn('stock_movements', $column)) {
                Schema::table('stock_movements', function (Blueprint $table) use ($column) {
                    $table->unsignedBigInteger($column)->nullable();
                });
            }
            $index = $column === 'from_stock_location_id'
                ? 'stock_movements_from_location_idx'
                : 'stock_movements_to_location_idx';
            if (! Schema::hasIndex('stock_movements', $index)) {
                Schema::table('stock_movements', function (Blueprint $table) use ($column, $index) {
                    $table->index($column, $index);
                });
            }
            if (! Schema::hasForeignKey('stock_movements', [$column])) {
                Schema::table('stock_movements', function (Blueprint $table) use ($column) {
                    $table->foreign($column)
                        ->references('id')
                        ->on('stock_locations')
                        ->nullOnDelete();
                });
            }
        }

        foreach ([
            'location_balance_before',
            'location_balance_after',
            'reserved_before',
            'reserved_after',
        ] as $column) {
            if (! Schema::hasColumn('stock_movements', $column)) {
                Schema::table('stock_movements', function (Blueprint $table) use ($column) {
                    $table->bigInteger($column)->nullable();
                });
            }
        }
    }

    private function createStockTransfersTable(): void
    {
        if (Schema::hasTable('stock_transfers')) {
            return;
        }

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            // Barang bisa di-hard-delete setelah transfer; riwayat
            // tetap terbaca dari snapshot kode/nama.
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('item_code_snapshot', 64)->nullable();
            $table->string('product_name_snapshot')->nullable();
            $table->foreignId('from_stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->foreignId('to_stock_location_id')->constrained('stock_locations')->restrictOnDelete();
            $table->unsignedBigInteger('quantity_pieces');
            $table->bigInteger('from_balance_before');
            $table->bigInteger('from_balance_after');
            $table->bigInteger('to_balance_before');
            $table->bigInteger('to_balance_after');
            $table->string('reason', 500);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 128)->nullable();
            $table->string('payload_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['actor_id', 'idempotency_key'], 'stock_transfers_actor_idempotency_unique');
            $table->index(['store_id', 'created_at'], 'stock_transfers_store_created_idx');
            $table->index(['product_id', 'created_at'], 'stock_transfers_product_created_idx');
            $table->index(['to_stock_location_id', 'created_at'], 'stock_transfers_to_created_idx');
        });
    }

    /**
     * Ubah akun gudang lama menjadi admin_gudang.
     *
     * Idempoten/resumable per akun dalam transaksi kecil: ikatan
     * lokasi diisi lebih dulu selagi penanda warehouse masih ada,
     * lalu pivot warehouse -> admin_gudang (dedupe bila akun sudah
     * memegang admin_gudang), terakhir role utama dihitung ulang
     * (sales bila memegang sales, selain itu admin_gudang).
     * Administrator tidak pernah disentuh.
     */
    private function convertWarehouseAccounts(): void
    {
        $userIds = DB::table('users')
            ->where('role', '!=', 'administrator')
            ->where(function ($query): void {
                $query->where('role', 'warehouse')
                    ->orWhereExists(function ($sub): void {
                        $sub->select(DB::raw(1))
                            ->from('user_accesses')
                            ->whereColumn('user_accesses.user_id', 'users.id')
                            ->where('user_accesses.access', 'warehouse');
                    });
            })
            ->orderBy('id')
            ->pluck('id');

        foreach ($userIds as $userId) {
            DB::transaction(function () use ($userId): void {
                $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
                if ($user === null || $user->role === 'administrator') {
                    return;
                }

                $accesses = DB::table('user_accesses')
                    ->where('user_id', $userId)
                    ->pluck('access')
                    ->all();

                $isLegacyWarehouse = $user->role === 'warehouse'
                    || in_array('warehouse', $accesses, true);
                if (! $isLegacyWarehouse) {
                    return;
                }

                // 1) Ikatan gudang luar: pertahankan ikatan external
                // aktif yang sudah ada (akun warehouse+admin_gudang);
                // selain itu ikat ke gudang luar aktif pertama store
                // ini; bila belum ada, biarkan null (belum terikat).
                $boundLocationId = $user->stock_location_id !== null
                    ? (int) $user->stock_location_id
                    : null;
                $boundIsValid = $boundLocationId !== null && DB::table('stock_locations')
                    ->where('id', $boundLocationId)
                    ->where('store_id', $user->store_id)
                    ->where('type', 'external')
                    ->where('is_active', true)
                    ->exists();

                if (! $boundIsValid) {
                    $firstExternalId = DB::table('stock_locations')
                        ->where('store_id', $user->store_id)
                        ->where('type', 'external')
                        ->where('is_active', true)
                        ->orderBy('id')
                        ->value('id');
                    $boundLocationId = $firstExternalId !== null ? (int) $firstExternalId : null;
                    DB::table('users')->where('id', $userId)->update([
                        'stock_location_id' => $boundLocationId,
                        'updated_at' => now(),
                    ]);
                }

                // 2) Pivot: warehouse -> admin_gudang, dedupe.
                $now = now();
                DB::table('user_accesses')->insertOrIgnore([[
                    'user_id' => $userId,
                    'access' => 'admin_gudang',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]]);
                DB::table('user_accesses')
                    ->where('user_id', $userId)
                    ->where('access', 'warehouse')
                    ->delete();

                // Akses lain yang sah dipertahankan; akses tak dikenal
                // selain sales/admin_gudang dibersihkan agar payload
                // akses karyawan hanya berisi dua nilai itu.
                DB::table('user_accesses')
                    ->where('user_id', $userId)
                    ->whereNotIn('access', ['sales', 'admin_gudang'])
                    ->delete();

                // Akun legacy tanpa pivot sales tetapi role sales tidak
                // mungkin bersamaan warehouse; role utama dari pivot
                // akhir + role lama sales.
                $finalAccesses = DB::table('user_accesses')
                    ->where('user_id', $userId)
                    ->pluck('access')
                    ->all();
                if ($user->role === 'sales' && ! in_array('sales', $finalAccesses, true)) {
                    DB::table('user_accesses')->insertOrIgnore([[
                        'user_id' => $userId,
                        'access' => 'sales',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]]);
                    $finalAccesses[] = 'sales';
                }

                // 3) Role utama: sales dulu, selain itu admin_gudang.
                DB::table('users')->where('id', $userId)->update([
                    'role' => in_array('sales', $finalAccesses, true) ? 'sales' : 'admin_gudang',
                    'stock_location_id' => $boundLocationId,
                    'updated_at' => $now,
                ]);
            });
        }

        // Sisa pivot warehouse milik administrator (data menyimpang)
        // dibuang: administrator tidak pernah masuk pivot karyawan.
        DB::table('user_accesses')
            ->where('access', 'warehouse')
            ->whereIn('user_id', DB::table('users')->where('role', 'administrator')->select('id'))
            ->delete();
    }

    /**
     * Alokasi consumed lama sudah mengurangi stok saat finalisasi
     * cara lama; tandai terkurangi penuh agar checklist setelah
     * migrasi tidak mengurangi lagi. Hanya baris yang belum
     * terkurangi yang disentuh (idempoten).
     */
    private function backfillConsumedAllocationsAsDeducted(): void
    {
        DB::table('order_item_stock_allocations')
            ->where('status', 'consumed')
            ->where('deducted_pieces', 0)
            ->where('return_offset_pieces', 0)
            ->orderBy('id')
            ->chunkById(500, function ($allocations): void {
                foreach ($allocations as $allocation) {
                    $finalizedAt = DB::table('orders')
                        ->where('id', $allocation->order_id)
                        ->value('finalized_at');

                    DB::table('order_item_stock_allocations')
                        ->where('id', $allocation->id)
                        ->where('deducted_pieces', 0)
                        ->update([
                            'deducted_pieces' => (int) $allocation->quantity_pieces,
                            'deducted_at' => $finalizedAt ?? $allocation->updated_at ?? now(),
                            'updated_at' => now(),
                        ]);
                }
            });

        // Checklist selesai yang seluruh alokasi lokasinya sudah
        // terkurangi (finalisasi cara lama) ditandai stoknya sudah
        // berkurang; checklist selesai pesanan confirmed yang belum
        // final TIDAK ditandai — pengurangannya terjadi saat
        // complete() dipanggil ulang setelah migrasi.
        $checklists = DB::table('warehouse_checklists')
            ->where('status', 'completed')
            ->whereNull('stock_deducted_at')
            ->orderBy('id')
            ->get(['id', 'order_id', 'stock_location_id', 'completed_at', 'completed_by']);

        foreach ($checklists as $checklist) {
            $allocations = DB::table('order_item_stock_allocations')
                ->where('order_id', $checklist->order_id)
                ->where('stock_location_id', $checklist->stock_location_id)
                ->whereIn('status', ['reserved', 'consumed'])
                ->get(['quantity_pieces', 'deducted_pieces', 'return_offset_pieces']);

            if ($allocations->isEmpty()) {
                continue;
            }

            $settled = $allocations->every(
                fn ($allocation): bool => (int) $allocation->deducted_pieces
                    + (int) $allocation->return_offset_pieces
                    >= (int) $allocation->quantity_pieces
            );

            if ($settled) {
                DB::table('warehouse_checklists')
                    ->where('id', $checklist->id)
                    ->whereNull('stock_deducted_at')
                    ->update([
                        'stock_deducted_at' => $checklist->completed_at ?? now(),
                        'stock_deducted_by' => $checklist->completed_by,
                        'updated_at' => now(),
                    ]);
            }
        }
    }
};
