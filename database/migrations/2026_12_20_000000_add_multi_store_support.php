<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-toko: tiap admin = toko terpisah dalam satu database.
 *
 * Data lama menjadi milik toko pertama (nama dari STORE_NAME), semua user
 * lama masuk toko pertama, dan kode/nomor dokumen menjadi unik per toko.
 *
 * Migrasi ini sengaja resumable/idempotent: DDL MySQL tidak transaksional,
 * jadi bila migrasi pernah berhenti di tengah (mis. error 1553 saat melepas
 * unique idempotency lama yang masih menopang foreign key actor_id),
 * menjalankan ulang migrasi harus menyelesaikan sisanya tanpa error
 * duplikat tabel/kolom/index dan tanpa membuat toko pertama kedua.
 */
return new class extends Migration
{
    /**
     * Tabel utama + rincian yang diberi penanda toko.
     *
     * @var list<string>
     */
    private array $tables = [
        'users',
        'products',
        'customers',
        'orders',
        'order_items',
        'sales',
        'sale_items',
        'sale_payments',
        'sales_returns',
        'sales_return_items',
        'sales_return_refunds',
        'sales_return_inspections',
        'sales_return_inspection_items',
        'stock_receipts',
        'stock_receipt_items',
        'stock_movements',
        'stock_operations',
        'stock_holds',
        'stock_reservations',
        'product_cost_histories',
        'audit_logs',
        'idempotency_keys',
    ];

    /**
     * Unik global lama -> unik per toko.
     *
     * @var array<string, list<string>>
     */
    private array $uniquePerStore = [
        'products' => ['item_code'],
        'stock_receipts' => ['receipt_number', 'idempotency_key'],
        'stock_operations' => ['operation_number', 'idempotency_key'],
        'orders' => ['order_number'],
        'sales' => ['sale_number'],
        'sales_returns' => ['return_number'],
        'sales_return_refunds' => ['refund_number'],
        'sales_return_inspections' => ['inspection_number'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('stores')) {
            Schema::create('stores', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        foreach ($this->tables as $table) {
            if (! Schema::hasColumn($table, 'store_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->foreignId('store_id')
                        ->nullable()
                        ->constrained('stores')
                        ->restrictOnDelete();
                });
            } elseif (! $this->hasForeignKeyOn($table, 'store_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->foreign('store_id')
                        ->references('id')
                        ->on('stores')
                        ->restrictOnDelete();
                });
            }
        }

        // Toko pertama menampung seluruh data lama. Bila migrasi sebelumnya
        // sudah sempat membuatnya, pakai ulang yang paling awal.
        $firstStoreId = DB::table('stores')->orderBy('id')->value('id');

        if ($firstStoreId === null) {
            $storeName = trim((string) config('invoice.store.name', 'Kelvin Toys'));
            if ($storeName === '') {
                $storeName = 'Kelvin Toys';
            }

            $firstStoreId = DB::table('stores')->insertGetId([
                'name' => $storeName,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($this->tables as $table) {
            DB::table($table)->whereNull('store_id')->update(['store_id' => $firstStoreId]);
        }

        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedBigInteger('store_id')->nullable(false)->change();
            });

            if (! $this->indexExists($table, "{$table}_store_id_index")) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->index('store_id');
                });
            }
        }

        foreach ($this->uniquePerStore as $table => $columns) {
            foreach ($columns as $column) {
                if ($this->indexExists($table, "{$table}_{$column}_unique")) {
                    Schema::table($table, function (Blueprint $blueprint) use ($table, $column) {
                        $blueprint->dropUnique("{$table}_{$column}_unique");
                    });
                }

                if (! $this->indexExists($table, "{$table}_store_{$column}_unique")) {
                    Schema::table($table, function (Blueprint $blueprint) use ($table, $column) {
                        $blueprint->unique(['store_id', $column], "{$table}_store_{$column}_unique");
                    });
                }
            }
        }

        // Unique lama (actor_id, operation, idempotency_key) dipakai MySQL
        // sebagai index penopang foreign key actor_id -> users, sedangkan
        // unique baru diawali store_id sehingga tidak menggantikannya.
        // Tanpa index pengganti yang diawali actor_id, drop unique lama
        // ditolak MySQL dengan error 1553. Tambahkan index biasa actor_id
        // terlebih dahulu, baru lepas unique lama.
        if (! $this->indexExists('idempotency_keys', 'idempotency_keys_actor_id_index')) {
            Schema::table('idempotency_keys', function (Blueprint $blueprint) {
                $blueprint->index('actor_id', 'idempotency_keys_actor_id_index');
            });
        }

        if ($this->indexExists('idempotency_keys', 'idempotency_actor_op_key_unique')) {
            Schema::table('idempotency_keys', function (Blueprint $blueprint) {
                $blueprint->dropUnique('idempotency_actor_op_key_unique');
            });
        }

        if (! $this->indexExists('idempotency_keys', 'idempotency_store_actor_op_key_unique')) {
            Schema::table('idempotency_keys', function (Blueprint $blueprint) {
                $blueprint->unique(
                    ['store_id', 'actor_id', 'operation', 'idempotency_key'],
                    'idempotency_store_actor_op_key_unique'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('idempotency_keys')) {
            if ($this->indexExists('idempotency_keys', 'idempotency_store_actor_op_key_unique')) {
                Schema::table('idempotency_keys', function (Blueprint $blueprint) {
                    $blueprint->dropUnique('idempotency_store_actor_op_key_unique');
                });
            }

            if (! $this->indexExists('idempotency_keys', 'idempotency_actor_op_key_unique')) {
                Schema::table('idempotency_keys', function (Blueprint $blueprint) {
                    $blueprint->unique(
                        ['actor_id', 'operation', 'idempotency_key'],
                        'idempotency_actor_op_key_unique'
                    );
                });
            }

            // Unique lama yang sudah pulih kembali menopang FK actor_id,
            // jadi index pengganti dari up() boleh dilepas.
            if ($this->indexExists('idempotency_keys', 'idempotency_keys_actor_id_index')) {
                Schema::table('idempotency_keys', function (Blueprint $blueprint) {
                    $blueprint->dropIndex('idempotency_keys_actor_id_index');
                });
            }
        }

        foreach ($this->uniquePerStore as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if ($this->indexExists($table, "{$table}_store_{$column}_unique")) {
                    Schema::table($table, function (Blueprint $blueprint) use ($table, $column) {
                        $blueprint->dropUnique("{$table}_store_{$column}_unique");
                    });
                }

                if (! $this->indexExists($table, "{$table}_{$column}_unique")) {
                    Schema::table($table, function (Blueprint $blueprint) use ($table, $column) {
                        $blueprint->unique($column, "{$table}_{$column}_unique");
                    });
                }
            }
        }

        foreach (array_reverse($this->tables) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'store_id')) {
                continue;
            }

            if ($this->indexExists($table, "{$table}_store_id_index")) {
                Schema::table($table, function (Blueprint $blueprint) use ($table) {
                    $blueprint->dropIndex("{$table}_store_id_index");
                });
            }

            if ($this->hasForeignKeyOn($table, 'store_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropConstrainedForeignId('store_id');
                });
            } else {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('store_id');
                });
            }
        }

        Schema::dropIfExists('stores');
    }

    private function indexExists(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $existing) {
            if (strtolower((string) ($existing['name'] ?? '')) === strtolower($index)) {
                return true;
            }
        }

        return false;
    }

    private function hasForeignKeyOn(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (in_array($column, $foreignKey['columns'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
};
