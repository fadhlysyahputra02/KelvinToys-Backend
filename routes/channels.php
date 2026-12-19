<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('store.{storeId}.inventory.updates', function (User $user, int $storeId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales())
        && (int) $user->store_id === $storeId;
});

Broadcast::channel('store.{storeId}.inventory.product.{productId}', function (User $user, int $storeId, int $productId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales())
        && (int) $user->store_id === $storeId
        && $productId > 0
        && Product::query()->whereKey($productId)->exists();
});
