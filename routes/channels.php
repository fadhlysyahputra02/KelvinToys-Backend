<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Notifikasi pribadi: hanya pemilik channel yang aktif yang boleh
// berlangganan, apa pun perannya (admin/sales/gudang).
Broadcast::channel('user.{userId}.notifications', function (User $user, int $userId): bool {
    return (bool) $user->is_active
        && (int) $user->id === $userId;
});

Broadcast::channel('store.{storeId}.inventory.updates', function (User $user, int $storeId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales() || $user->isWarehouse())
        && (int) $user->store_id === $storeId;
});

Broadcast::channel('store.{storeId}.inventory.product.{productId}', function (User $user, int $storeId, int $productId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales() || $user->isWarehouse())
        && (int) $user->store_id === $storeId
        && $productId > 0
        && Product::query()->whereKey($productId)->exists();
});
