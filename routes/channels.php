<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('inventory.updates', function (User $user): bool {
    return (bool) $user->is_active && ($user->isAdministrator() || $user->isSales());
});

Broadcast::channel('inventory.product.{productId}', function (User $user, int $productId): bool {
    return (bool) $user->is_active
        && ($user->isAdministrator() || $user->isSales())
        && $productId > 0;
});
