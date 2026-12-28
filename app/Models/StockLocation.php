<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lokasi stok di dalam satu store: satu lokasi bawaan type=store dan
 * nol atau lebih gudang luar type=external.
 */
class StockLocation extends Model
{
    use BelongsToStore;

    public const TYPE_STORE = 'store';

    public const TYPE_EXTERNAL = 'external';

    protected $fillable = [
        'store_id',
        'type',
        'name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function productStocks(): HasMany
    {
        return $this->hasMany(ProductStockLocation::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function isStore(): bool
    {
        return $this->type === self::TYPE_STORE;
    }

    public function isExternal(): bool
    {
        return $this->type === self::TYPE_EXTERNAL;
    }

    /**
     * Label keterangan lokasi untuk checklist/struk gudang:
     * "Stock Gudang Store" atau "Stock Gudang Luar {nama}".
     */
    public function label(): string
    {
        return $this->isStore()
            ? 'Stock Gudang Store'
            : 'Stock Gudang Luar '.$this->name;
    }

    /**
     * Urutan alokasi: lokasi store dulu, lalu gudang luar urut dibuat.
     */
    public function scopeAllocationOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw("CASE WHEN type = 'store' THEN 0 ELSE 1 END ASC")
            ->orderBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'store_id' => (int) $this->store_id,
            'type' => $this->type,
            'name' => $this->name,
            'label' => $this->label(),
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
