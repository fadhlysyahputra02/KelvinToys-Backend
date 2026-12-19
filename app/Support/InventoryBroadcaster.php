<?php

namespace App\Support;

use App\Events\InventoryAvailabilityChanged;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Throwable;

class InventoryBroadcaster
{
    /**
     * Dispatch inventory invalidation event strictly AFTER DB commit.
     * Broadcast transport failures never roll back or fail committed stock transactions.
     */
    public static function dispatchAfterCommit(
        int $productId,
        int $inventoryRevision,
        string $reason,
        ?int $storeId = null,
    ): void {
        $serverTime = now()->toIso8601String();
        // Pemanggil yang sudah tahu toko (mis. import massal) dapat
        // melewatkan query tambahan per barang.
        $storeId ??= (int) (Product::withoutGlobalScopes()->whereKey($productId)->value('store_id') ?? 0);

        if ($storeId <= 0) {
            return;
        }

        DB::afterCommit(static function () use ($storeId, $productId, $inventoryRevision, $reason, $serverTime): void {
            try {
                event(new InventoryAvailabilityChanged(
                    storeId: $storeId,
                    productId: $productId,
                    inventoryRevision: $inventoryRevision,
                    reason: $reason,
                    serverTime: $serverTime,
                ));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
