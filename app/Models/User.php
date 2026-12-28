<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['store_id', 'stock_location_id', 'name', 'username', 'password'])]
#[Hidden(['password', 'remember_token', 'auth_version'])]
class User extends Authenticatable
{
    public const ROLE_ADMINISTRATOR = 'administrator';

    public const ROLE_SALES = 'sales';

    public const ROLE_WAREHOUSE = 'warehouse';

    /** Admin gudang luar: terikat satu stock_location type=external. */
    public const ROLE_ADMIN_GUDANG = 'admin_gudang';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'stock_location_id' => 'integer',
            'is_active' => 'boolean',
            'auth_version' => 'integer',
            'password' => 'hashed',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function isAdministrator(): bool
    {
        return $this->role === self::ROLE_ADMINISTRATOR;
    }

    public function isSales(): bool
    {
        return $this->role === self::ROLE_SALES;
    }

    public function isWarehouse(): bool
    {
        return $this->role === self::ROLE_WAREHOUSE;
    }

    public function isAdminGudang(): bool
    {
        return $this->role === self::ROLE_ADMIN_GUDANG;
    }

    /**
     * Role lapangan yang dikunci satu perangkat saat login (sales &
     * gudang). Administrator tidak dibatasi.
     */
    public function isSingleDeviceRole(): bool
    {
        return $this->isSales() || $this->isWarehouse() || $this->isAdminGudang();
    }

    /**
     * Public-safe user payload for API responses.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'role' => $this->role,
            'is_active' => $this->is_active,
            'store_id' => $this->store_id !== null ? (int) $this->store_id : null,
            'store' => $this->store?->toApiArray(),
            'stock_location_id' => $this->stock_location_id !== null ? (int) $this->stock_location_id : null,
            'stock_location' => $this->stock_location_id !== null
                ? $this->stockLocation?->toApiArray()
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
