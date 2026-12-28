<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ResetOperationalData extends Command
{
    protected $signature = 'app:reset-operational-data
                            {--execute : Jalankan penghapusan permanen (tanpa flag ini hanya dry-run)}
                            {--confirm-database= : Konfirmasi nama database aktif secara eksplisit}
                            {--keep-customers : Pertahankan data master customers}
                            {--keep-cost : Pertahankan latest_cost_piece pada products}';

    protected $description = 'Kosongkan data transaksi/operasional secara instan sambil mempertahankan users, sesi login, dan master products (default dry-run).';

    /**
     * @var list<string>
     */
    private const TRANSACTION_TABLES = [
        'order_item_stock_allocations',
        'warehouse_checklist_items',
        'warehouse_checklists',
        'sales_return_inspection_items',
        'sales_return_inspections',
        'sales_return_refunds',
        'sales_return_items',
        'sales_returns',
        'sale_payments',
        'sale_items',
        'sales',
        'stock_holds',
        'stock_reservations',
        'order_items',
        'orders',
        'stock_operations',
        'stock_movements',
        'stock_receipt_items',
        'stock_receipts',
        'product_cost_histories',
        'idempotency_keys',
        'audit_logs',
    ];

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('DITOLAK: Perintah ini tidak diizinkan berjalan di environment production.');

            return self::FAILURE;
        }

        $driver = DB::getDriverName();
        $databaseName = $this->resolveDatabaseName($driver);

        $tables = self::TRANSACTION_TABLES;
        if (! (bool) $this->option('keep-customers')) {
            $tables[] = 'customers';
        }

        $existingTables = array_values(array_filter(
            $tables,
            static fn (string $table): bool => Schema::hasTable($table)
        ));

        $this->info("Environment : ".app()->environment()." (driver: {$driver})");
        $this->info("Database    : {$databaseName}");
        $this->info('Dipertahankan: users, sessions, personal_access_tokens, products'.((bool) $this->option('keep-customers') ? ', customers' : ''));
        $this->newLine();

        $rows = [];
        foreach ($existingTables as $table) {
            $rows[] = [$table, (string) DB::table($table)->count()];
        }
        $this->table(['Tabel yang Akan Dikosongkan', 'Jumlah Baris Saat Ini'], $rows);

        $productCount = Schema::hasTable('products') ? DB::table('products')->count() : 0;
        $costAction = (bool) $this->option('keep-cost') ? 'dipertahankan' : 'direset ke NULL';
        $this->line("Master products ({$productCount} baris): saldo stok & has_stock_history direset ke 0, latest_cost_piece {$costAction}.");

        if (! (bool) $this->option('execute')) {
            $this->newLine();
            $this->comment('MODE DRY-RUN: Tidak ada data yang diubah.');
            $this->line("Untuk eksekusi nyata: php artisan app:reset-operational-data --execute --confirm-database={$databaseName}");

            return self::SUCCESS;
        }

        $confirmed = $this->option('confirm-database');
        if ($confirmed === null || $confirmed === '') {
            $confirmed = (string) $this->ask("Ketik nama database aktif ({$databaseName}) untuk mengonfirmasi reset data operasional");
        }

        if ($confirmed !== $databaseName) {
            $this->error("Konfirmasi database tidak cocok ('{$confirmed}' != '{$databaseName}'). Dibatalkan.");

            return self::FAILURE;
        }

        $this->clearTablesAndResetProducts($driver, $existingTables, (bool) $this->option('keep-cost'));

        $this->info('Selesai: seluruh data operasional berhasil dikosongkan dan saldo produk direset bersih.');

        return self::SUCCESS;
    }

    private function resolveDatabaseName(string $driver): string
    {
        if ($driver === 'mysql') {
            return (string) (DB::selectOne('SELECT DATABASE() as db')->db ?? config('database.connections.mysql.database'));
        }

        return (string) config("database.connections.{$driver}.database", $driver);
    }

    /**
     * @param  list<string>  $tables
     */
    private function clearTablesAndResetProducts(string $driver, array $tables, bool $keepCost): void
    {
        if ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        } elseif ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF');
        }

        try {
            $useTruncate = $driver === 'mysql' && DB::transactionLevel() === 0;

            foreach ($tables as $table) {
                if ($useTruncate) {
                    DB::table($table)->truncate();
                } else {
                    DB::table($table)->delete();
                }
            }

            if (Schema::hasTable('products')) {
                $updates = [
                    'sellable_stock' => 0,
                    'reserved_stock' => 0,
                    'unsellable_stock' => 0,
                    'return_pending_inspection_stock' => 0,
                    'has_stock_history' => false,
                    'inventory_revision' => DB::raw('inventory_revision + 1'),
                ];

                if (! $keepCost) {
                    $updates['latest_cost_piece'] = null;
                }

                DB::table('products')->update($updates);

                if (Schema::hasTable('product_stock_locations')) {
                    DB::table('product_stock_locations')->update([
                        'quantity_pieces' => 0,
                        'reserved_pieces' => 0,
                    ]);
                }
            }
        } catch (Throwable $e) {
            throw $e;
        } finally {
            if ($driver === 'mysql') {
                DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            } elseif ($driver === 'sqlite') {
                DB::statement('PRAGMA foreign_keys = ON');
            }
        }
    }
}
