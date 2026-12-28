<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Notifikasi pribadi: hanya pemilik channel yang aktif yang boleh
// berlangganan, apa pun perannya (admin utama/sales/admin_gudang).
Broadcast::channel('user.{userId}.notifications', function (User $user, int $userId): bool {
    return (bool) $user->is_active
        && (int) $user->id === $userId;
});

Broadcast::channel('store.{storeId}.inventory.updates', function (User $user, int $storeId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales() || $user->isAdminGudang())
        && (int) $user->store_id === $storeId;
});

Broadcast::channel('store.{storeId}.inventory.product.{productId}', function (User $user, int $storeId, int $productId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales() || $user->isAdminGudang())
        && (int) $user->store_id === $storeId
        && $productId > 0
        && Product::query()->whereKey($productId)->exists();
});

// Checklist realtime: admin utama semua lokasi tokonya; admin_gudang
// terikat gudang luar (payload grup lokasi sama dengan API admin).
// Admin gudang belum terikat tidak boleh berlangganan.
Broadcast::channel('store.{storeId}.checklists.updates', function (User $user, int $storeId): bool {
    return (bool) $user->is_active
        && (int) $user->store_id === $storeId
        && ($user->isAdministrator()
            || ($user->isAdminGudang() && $user->stock_location_id !== null));
});

Broadcast::channel('store.{storeId}.checklists.order.{orderId}', function (User $user, int $storeId, int $orderId): bool {
    return (bool) $user->is_active
        && (int) $user->store_id === $storeId
        && $orderId > 0
        && ($user->isAdministrator()
            || ($user->isAdminGudang() && $user->stock_location_id !== null));
});
