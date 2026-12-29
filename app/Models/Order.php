<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use BelongsToStore, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FINALIZED = 'finalized';

    public const CUSTOMER_TYPE_MASTER = 'master';

    public const CUSTOMER_TYPE_MANUAL = 'manual';

    protected $fillable = [
        'store_id',
        'order_number',
        'status',
        'owner_id',
        'customer_id',
        'customer_type',
        'customer_name_snapshot',
        'total_amount',
        'notes',
        'revision_reason',
        'cancel_reason',
        'version',
        'confirmed_at',
        'confirmed_by',
        'last_revised_at',
        'last_revised_by',
        'cancelled_at',
        'cancelled_by',
        'finalized_at',
        'finalized_by',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'customer_id' => 'integer',
            'total_amount' => 'decimal:2',
            'version' => 'integer',
            'hold_revision' => 'integer',
            'confirmed_at' => 'datetime',
            'last_revised_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'finalized_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    public function holds(): HasMany
    {
        return $this->hasMany(StockHold::class);
    }

    public function sale(): HasOne
    {
        return $this->hasOne(Sale::class);
    }

    /**
     * Checklist per lokasi ambil (store + tiap gudang luar yang
     * kebagian alokasi).
     */
    public function warehouseChecklists(): HasMany
    {
        return $this->hasMany(WarehouseChecklist::class)->orderBy('id');
    }

    /** @deprecated Pakai warehouseChecklists(); dipertahankan untuk kompatibilitas. */
    public function warehouseChecklist(): HasOne
    {
        return $this->hasOne(WarehouseChecklist::class)->orderBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeItems = false): array
    {
        $data = [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'owner' => $this->relationLoaded('owner') && $this->owner ? [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'username' => $this->owner->username,
            ] : ['id' => $this->owner_id],
            'customer_id' => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customer_type' => $this->customer_type,
            'customer_name_snapshot' => $this->customer_name_snapshot,
            'total_amount' => (string) $this->total_amount,
            'notes' => $this->notes,
            'revision_reason' => $this->revision_reason,
            'cancel_reason' => $this->cancel_reason,
            'version' => (int) $this->version,
            'hold_revision' => (int) ($this->hold_revision ?? 1),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'last_revised_at' => $this->last_revised_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'finalized_at' => $this->finalized_at?->toIso8601String(),
            'sale_id' => $this->relationLoaded('sale') ? $this->sale?->id : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($includeItems && $this->relationLoaded('items')) {
            $data['items'] = $this->items->map(
                fn (OrderItem $item): array => $item->toApiArray()
            )->all();
        }

        return $data;
    }
}
