<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log riwayat pergerakan stok. Setiap pergerakan (transfer,
 * pengurangan checklist, edit qty, tambah/hapus stok, cancel/release
 * reservasi, retur) mencatat siapa (actor), kapan (created_at),
 * dari/ke lokasi, qty fisik lokasi sebelum/sesudah
 * (location_balance_*), saldo reservasi lokasi sebelum/sesudah
 * (reserved_*), dan referensi order/checklist/transfer/operasi.
 * `balance_before/after` adalah saldo agregat produk (kompatibilitas
 * lama); saldo per lokasi ada di location_balance_*.
 */
class StockMovement extends Model
{
    use BelongsToStore;

    public const TYPE_CHECKLIST_DEDUCTION = 'checklist_deduction';

    public const TYPE_TRANSFER_OUT = 'transfer_out';

    public const TYPE_TRANSFER_IN = 'transfer_in';

    public const TYPE_RESERVATION_RELEASED = 'reservation_released';

    public const TYPE_CANCEL_RESTOCK = 'cancel_restock';

    public const TYPE_REVISION_RESTOCK = 'revision_restock';

    public const TYPE_RETURN_OFFSET = 'return_offset';

    /** @var list<string> */
    public const ALL_TYPES = [
        'initial_stock',
        'restock',
        'sale',
        self::TYPE_CHECKLIST_DEDUCTION,
        self::TYPE_TRANSFER_OUT,
        self::TYPE_TRANSFER_IN,
        self::TYPE_RESERVATION_RELEASED,
        self::TYPE_CANCEL_RESTOCK,
        self::TYPE_REVISION_RESTOCK,
        self::TYPE_RETURN_OFFSET,
        'return_received',
        'return_inspection_out',
        'return_inspection_sellable',
        'return_inspection_unsellable',
        'external_warehouse_adjustment',
        'external_warehouse_stock_removed',
    ];

    public const BUCKET_SELLABLE = 'sellable';

    public const BUCKET_UNSELLABLE = 'unsellable';

    public const BUCKET_RETURN_PENDING_INSPECTION = 'return_pending_inspection';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'product_id',
        'stock_location_id',
        'from_stock_location_id',
        'to_stock_location_id',
        'location_balance_before',
        'location_balance_after',
        'reserved_before',
        'reserved_after',
        'item_code_snapshot',
        'product_name_snapshot',
        'stock_bucket',
        'movement_type',
        'quantity_delta',
        'balance_before',
        'balance_after',
        'reference_type',
        'reference_id',
        'pair_group_id',
        'actor_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'integer',
            'balance_before' => 'integer',
            'balance_after' => 'integer',
            'reference_id' => 'integer',
            'stock_location_id' => 'integer',
            'from_stock_location_id' => 'integer',
            'to_stock_location_id' => 'integer',
            'location_balance_before' => 'integer',
            'location_balance_after' => 'integer',
            'reserved_before' => 'integer',
            'reserved_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function fromStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'from_stock_location_id');
    }

    public function toStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'to_stock_location_id');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function locationArray(string $relation, ?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $location = $this->relationLoaded($relation) ? $this->{$relation} : null;

        return $location !== null
            ? $location->toApiArray()
            : ['id' => (int) $id];
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'stock_location_id' => $this->stock_location_id !== null ? (int) $this->stock_location_id : null,
            'stock_location' => $this->locationArray('stockLocation', $this->stock_location_id !== null ? (int) $this->stock_location_id : null),
            'from_stock_location_id' => $this->from_stock_location_id !== null ? (int) $this->from_stock_location_id : null,
            'from_stock_location' => $this->locationArray('fromStockLocation', $this->from_stock_location_id !== null ? (int) $this->from_stock_location_id : null),
            'to_stock_location_id' => $this->to_stock_location_id !== null ? (int) $this->to_stock_location_id : null,
            'to_stock_location' => $this->locationArray('toStockLocation', $this->to_stock_location_id !== null ? (int) $this->to_stock_location_id : null),
            'location_balance_before' => $this->location_balance_before !== null ? (int) $this->location_balance_before : null,
            'location_balance_after' => $this->location_balance_after !== null ? (int) $this->location_balance_after : null,
            'reserved_before' => $this->reserved_before !== null ? (int) $this->reserved_before : null,
            'reserved_after' => $this->reserved_after !== null ? (int) $this->reserved_after : null,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'stock_bucket' => $this->stock_bucket ?? self::BUCKET_SELLABLE,
            'product' => $this->relationLoaded('product') && $this->product ? [
                'id' => $this->product->id,
                'item_code' => $this->product->item_code,
                'name' => $this->product->name,
            ] : null,
            'movement_type' => $this->movement_type,
            'quantity_delta' => (int) $this->quantity_delta,
            'balance_before' => (int) $this->balance_before,
            'balance_after' => (int) $this->balance_after,
            'reference_type' => $this->reference_type,
            'reference_id' => (int) $this->reference_id,
            'pair_group_id' => $this->pair_group_id,
            'actor' => $this->relationLoaded('actor') && $this->actor ? [
                'id' => $this->actor->id,
                'name' => $this->actor->name,
                'username' => $this->actor->username,
            ] : ['id' => $this->actor_id],
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
