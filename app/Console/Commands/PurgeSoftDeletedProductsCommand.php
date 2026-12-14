<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\ProductDeleteService;
use Illuminate\Console\Command;

class PurgeSoftDeletedProductsCommand extends Command
{
    protected $signature = 'app:purge-soft-deleted-products
                            {--id=* : ID spesifik produk soft-deleted yang akan diperiksa/dihapus}
                            {--execute : Eksekusi hard delete permanen (default: dry-run tanpa mengubah data)}
                            {--force : Lewati konfirmasi interaktif saat --execute}';

    protected $description = 'Periksa (dry-run) atau bersihkan permanen record produk soft-deleted yang eligible';

    public function handle(ProductDeleteService $deleteService): int
    {
        $ids = array_values(array_filter(
            array_map('intval', (array) $this->option('id')),
            static fn (int $id): bool => $id > 0,
        ));

        $query = Product::onlyTrashed()->orderBy('id');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }

        $products = $query->get();

        if ($products->isEmpty()) {
            $this->info('Tidak ditemukan record produk soft-deleted yang cocok.');

            return self::SUCCESS;
        }

        $eligibleIds = [];
        $rows = [];

        foreach ($products as $product) {
            $check = $deleteService->checkEligibility($product);
            $status = $check['eligible'] ? 'ELIGIBLE' : 'BLOCKED';
            $reason = $check['eligible'] ? '-' : implode(', ', $check['reasons']);

            if ($check['eligible']) {
                $eligibleIds[] = $product->id;
            }

            $rows[] = [
                $product->id,
                $product->item_code,
                $product->name,
                $product->deleted_at?->toIso8601String() ?? '-',
                $status,
                $reason,
            ];
        }

        $this->table(
            ['ID', 'Kode', 'Nama', 'Deleted At', 'Status', 'Alasan'],
            $rows,
        );

        $execute = (bool) $this->option('execute');
        if (! $execute) {
            $this->info('Mode DRY RUN: tidak ada data yang diubah.');

            return self::SUCCESS;
        }

        if ($eligibleIds === []) {
            $this->warn('Tidak ada produk yang eligible untuk dihapus permanen.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm(
            sprintf('Hapus permanen %d produk soft-deleted yang eligible? Tindakan ini tidak dapat dibatalkan.', count($eligibleIds))
        )) {
            $this->info('Eksekusi dibatalkan.');

            return self::SUCCESS;
        }

        $purged = 0;
        $skipped = 0;

        foreach ($eligibleIds as $productId) {
            $res = $deleteService->purgeSoftDeleted($productId);
            if (! empty($res['deleted'])) {
                $purged++;
                $this->line("Purged ID {$res['product_id']} ({$res['item_code']}).");
            } else {
                $skipped++;
                $this->warn("Skipped ID {$productId}: tidak lagi eligible atau tidak ditemukan.");
            }
        }

        $this->info("Selesai: {$purged} produk dihapus permanen, {$skipped} dilewati.");

        return self::SUCCESS;
    }
}
