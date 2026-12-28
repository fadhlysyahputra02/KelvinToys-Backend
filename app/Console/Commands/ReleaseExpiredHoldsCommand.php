<?php

namespace App\Console\Commands;

use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\StockHold;
use App\Support\InventoryBroadcaster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReleaseExpiredHoldsCommand extends Command
{
    protected $signature = 'app:release-expired-holds';

    protected $description = 'Tandai hold sementara yang telah melewati expires_at sebagai expired dan terbitkan update realtime';

    public function handle(): int
    {
        $now = now();
        $expiredCount = 0;

        DB::transaction(function () use ($now, &$expiredCount): void {
            $expiredHolds = StockHold::query()
                ->where('status', StockHold::STATUS_ACTIVE)
                ->where('expires_at', '<=', $now)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($expiredHolds->isEmpty()) {
                return;
            }

            $productIds = $expiredHolds->pluck('product_id')->unique()->sort()->values()->all();
            $products = Product::query()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Alokasi lokasi hold yang kedaluwarsa ikut expired agar
            // qty-nya kembali tersedia di lokasi asal.
            OrderItemStockAllocation::withoutGlobalScopes()
                ->whereIn('stock_hold_id', $expiredHolds->pluck('id')->all())
                ->where('status', OrderItemStockAllocation::STATUS_HELD)
                ->update(['status' => OrderItemStockAllocation::STATUS_EXPIRED]);

            foreach ($expiredHolds as $hold) {
                $hold->status = StockHold::STATUS_EXPIRED;
                $hold->released_at = $now;
                $hold->release_reason = 'ttl_expired';
                $hold->save();
                $expiredCount++;
            }

            foreach ($products as $product) {
                $product->inventory_revision = ((int) ($product->inventory_revision ?? 1)) + 1;
                $product->save();

                InventoryBroadcaster::dispatchAfterCommit(
                    $product->id,
                    (int) $product->inventory_revision,
                    'hold_expired',
                );
            }
        });

        $this->info("Released {$expiredCount} expired holds.");

        return self::SUCCESS;
    }
}
