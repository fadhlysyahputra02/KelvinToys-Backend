<?php

namespace App\Support;

use App\Events\InventoryAvailabilityChanged;
use Illuminate\Support\Facades\DB;
use Throwable;

class InventoryBroadcaster
{
    /**
     * Dispatch inventory invalidation event strictly AFTER DB commit.
     * Broadcast transport failures never roll back or fail committed stock transactions.
     */
    public static function dispatchAfterCommit(int $productId, int $inventoryRevision, string $reason): void
    {
        $serverTime = now()->toIso8601String();

        DB::afterCommit(static function () use ($productId, $inventoryRevision, $reason, $serverTime): void {
            try {
                event(new InventoryAvailabilityChanged(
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
