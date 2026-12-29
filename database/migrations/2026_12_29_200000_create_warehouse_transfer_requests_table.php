<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permintaan pindah stok gudang luar -> store oleh admin_gudang,
 * menunggu persetujuan admin utama.
 *
 * Stok TIDAK bergerak saat permintaan dibuat; pergerakan baru
 * terjadi saat admin utama menyetujui (tercatat stock_transfers +
 * pasangan stock_movements seperti transfer langsung, dirujuk
 * stock_transfer_id di sini). Penolakan tidak menggerakkan stok.
 *
 * Resumable: DDL MySQL implicit-commit per statement, jadi setiap
 * langkah dijaga hasTable/hasColumn/hasIndex/hasForeignKey.
 * Menjalankan up() ulang dari keadaan selesai adalah no-op, dan
 * dari keadaan parsial (tabel ada tetapi kolom/index/FK belum
 * lengkap) melanjutkan sisa langkahnya.
 */
return new class extends Migration
{
    private const TABLE = 'warehouse_transfer_requests';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                // Barang bisa di-hard-delete selagi permintaan
                // tercatat; snapshot kode/nama menjaga riwayat tetap
                // terbaca (permintaan pending barang terhapus hanya
                // bisa ditolak, tidak bisa disetujui).
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->string('item_code_snapshot', 64)->nullable();
                $table->string('product_name_snapshot')->nullable();
                $table->foreignId('from_stock_location_id')->constrained('stock_locations')->restrictOnDelete();
                $table->foreignId('to_stock_location_id')->constrained('stock_locations')->restrictOnDelete();
                $table->unsignedBigInteger('quantity_pieces');
                $table->string('reason', 500)->nullable();
                $table->string('status', 16)->default('pending');
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_reason', 500)->nullable();
                $table->foreignId('stock_transfer_id')->nullable()->constrained('stock_transfers')->nullOnDelete();
                $table->timestamps();

                $table->index(['store_id', 'status', 'id'], 'wtr_store_status_id_idx');
                $table->index(['store_id', 'from_stock_location_id', 'status'], 'wtr_store_from_status_idx');
                $table->index(['requested_by', 'status'], 'wtr_requested_by_status_idx');
            });

            return;
        }

        $this->ensureColumns();
        $this->ensureIndexes();
        $this->ensureForeignKeys();
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    /**
     * Kolom yang mungkin belum ada pada keadaan parsial. Kolom FK
     * ditambah sebagai unsignedBigInteger polos; FK-nya dipasang
     * terpisah di ensureForeignKeys() agar urutan aman di MySQL.
     */
    private function ensureColumns(): void
    {
        $columns = [
            'store_id' => fn (Blueprint $table) => $table->unsignedBigInteger('store_id')->nullable(),
            'product_id' => fn (Blueprint $table) => $table->unsignedBigInteger('product_id')->nullable(),
            'item_code_snapshot' => fn (Blueprint $table) => $table->string('item_code_snapshot', 64)->nullable(),
            'product_name_snapshot' => fn (Blueprint $table) => $table->string('product_name_snapshot')->nullable(),
            'from_stock_location_id' => fn (Blueprint $table) => $table->unsignedBigInteger('from_stock_location_id')->nullable(),
            'to_stock_location_id' => fn (Blueprint $table) => $table->unsignedBigInteger('to_stock_location_id')->nullable(),
            'quantity_pieces' => fn (Blueprint $table) => $table->unsignedBigInteger('quantity_pieces')->default(0),
            'reason' => fn (Blueprint $table) => $table->string('reason', 500)->nullable(),
            'status' => fn (Blueprint $table) => $table->string('status', 16)->default('pending'),
            'requested_by' => fn (Blueprint $table) => $table->unsignedBigInteger('requested_by')->nullable(),
            'reviewed_by' => fn (Blueprint $table) => $table->unsignedBigInteger('reviewed_by')->nullable(),
            'reviewed_at' => fn (Blueprint $table) => $table->timestamp('reviewed_at')->nullable(),
            'review_reason' => fn (Blueprint $table) => $table->string('review_reason', 500)->nullable(),
            'stock_transfer_id' => fn (Blueprint $table) => $table->unsignedBigInteger('stock_transfer_id')->nullable(),
            'created_at' => fn (Blueprint $table) => $table->timestamp('created_at')->nullable(),
            'updated_at' => fn (Blueprint $table) => $table->timestamp('updated_at')->nullable(),
        ];

        foreach ($columns as $column => $definition) {
            if (! Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, $definition);
            }
        }
    }

    private function ensureIndexes(): void
    {
        $indexes = [
            'wtr_store_status_id_idx' => ['store_id', 'status', 'id'],
            'wtr_store_from_status_idx' => ['store_id', 'from_stock_location_id', 'status'],
            'wtr_requested_by_status_idx' => ['requested_by', 'status'],
        ];

        foreach ($indexes as $name => $columns) {
            if (! Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($columns, $name) {
                    $table->index($columns, $name);
                });
            }
        }
    }

    private function ensureForeignKeys(): void
    {
        // [kolom, tabel tujuan, on delete]
        $foreignKeys = [
            ['store_id', 'stores', 'restrict'],
            ['product_id', 'products', 'set null'],
            ['from_stock_location_id', 'stock_locations', 'restrict'],
            ['to_stock_location_id', 'stock_locations', 'restrict'],
            ['requested_by', 'users', 'restrict'],
            ['reviewed_by', 'users', 'set null'],
            ['stock_transfer_id', 'stock_transfers', 'set null'],
        ];

        foreach ($foreignKeys as [$column, $references, $onDelete]) {
            if (! Schema::hasColumn(self::TABLE, $column)
                || Schema::hasForeignKey(self::TABLE, [$column])) {
                continue;
            }

            Schema::table(self::TABLE, function (Blueprint $table) use ($column, $references, $onDelete) {
                $foreign = $table->foreign($column)
                    ->references('id')
                    ->on($references);
                if ($onDelete === 'set null') {
                    $foreign->nullOnDelete();
                } else {
                    $foreign->restrictOnDelete();
                }
            });
        }
    }
};
