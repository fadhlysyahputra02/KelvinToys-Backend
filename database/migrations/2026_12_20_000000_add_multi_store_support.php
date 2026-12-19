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
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('store_id')
                    ->nullable()
                    ->constrained('stores')
                    ->restrictOnDelete();
            });
        }

        // Toko pertama menampung seluruh data lama.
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

        foreach ($this->tables as $table) {
            DB::table($table)->whereNull('store_id')->update(['store_id' => $firstStoreId]);
        }

        foreach ($this->tables as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedBigInteger('store_id')->nullable(false)->change();
                $blueprint->index('store_id');
            });
        }

        foreach ($this->uniquePerStore as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
                foreach ($columns as $column) {
                    $blueprint->dropUnique("{$table}_{$column}_unique");
                    $blueprint->unique(['store_id', $column], "{$table}_store_{$column}_unique");
                }
            });
        }

        Schema::table('idempotency_keys', function (Blueprint $blueprint) {
            $blueprint->dropUnique('idempotency_actor_op_key_unique');
            $blueprint->unique(
                ['store_id', 'actor_id', 'operation', 'idempotency_key'],
                'idempotency_store_actor_op_key_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $blueprint) {
            $blueprint->dropUnique('idempotency_store_actor_op_key_unique');
            $blueprint->unique(
                ['actor_id', 'operation', 'idempotency_key'],
                'idempotency_actor_op_key_unique'
            );
        });

        foreach ($this->uniquePerStore as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
                foreach ($columns as $column) {
                    $blueprint->dropUnique("{$table}_store_{$column}_unique");
                    $blueprint->unique($column, "{$table}_{$column}_unique");
                }
            });
        }

        foreach (array_reverse($this->tables) as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropIndex(['store_id']);
                $blueprint->dropConstrainedForeignId('store_id');
            });
        }

        Schema::dropIfExists('stores');
    }
};
