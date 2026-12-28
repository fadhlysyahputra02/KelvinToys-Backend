<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarehouseChecklist extends Model
{
    use BelongsToStore;

    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'store_id',
        'order_id',
        'stock_location_id',
        'status',
        'completed_by',
        'completed_at',
        'stock_deducted_at',
        'stock_deducted_by',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'stock_location_id' => 'integer',
            'completed_by' => 'integer',
            'completed_at' => 'datetime',
            'stock_deducted_by' => 'integer',
            'stock_deducted_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(WarehouseChecklistItem::class)->orderBy('id');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function deductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stock_deducted_by');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * Stok lokasi checklist ini sudah berkurang (tepat sekali).
     * Membuka lagi checklist tidak mengembalikan stok; menyelesaikan
     * ulang tidak mengurangi lagi.
     */
    public function isStockDeducted(): bool
    {
        return $this->stock_deducted_at !== null;
    }
}
