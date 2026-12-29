<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Permintaan pindah stok gudang luar -> store oleh admin_gudang.
 *
 * Stok belum bergerak selagi status pending. Persetujuan admin
 * utama menggerakkan stok atomik (stock_transfers + pasangan
 * stock_movements, dirujuk stock_transfer_id) dan mengubah status
 * menjadi approved; penolakan mengubah status menjadi rejected
 * tanpa mutasi stok. Permintaan yang sudah ditinjau tidak bisa
 * ditinjau lagi.
 */
class WarehouseTransferRequest extends Model
{
    use BelongsToStore;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'store_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'from_stock_location_id',
        'to_stock_location_id',
        'quantity_pieces',
        'reason',
        'status',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
        'review_reason',
        'stock_transfer_id',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'product_id' => 'integer',
            'from_stock_location_id' => 'integer',
            'to_stock_location_id' => 'integer',
            'quantity_pieces' => 'integer',
            'requested_by' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'stock_transfer_id' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function fromStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'from_stock_location_id');
    }

    public function toStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'to_stock_location_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Payload permintaan untuk API (kontrak frontend):
     * id, product_id, product_name, product_code,
     * from/to_stock_location_id + from/to_location_name,
     * quantity_pieces, reason, status, requested_by{id,name,username},
     * reviewed_by (null atau {id,name,username}), reviewed_at,
     * created_at. Field tambahan: review_reason (alasan penolakan),
     * stock_transfer_id (transfer hasil persetujuan), label lokasi.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $product = $this->relationLoaded('product') ? $this->product : null;
        $from = $this->relationLoaded('fromStockLocation') ? $this->fromStockLocation : null;
        $to = $this->relationLoaded('toStockLocation') ? $this->toStockLocation : null;
        $requester = $this->relationLoaded('requester') ? $this->requester : null;
        $reviewer = $this->relationLoaded('reviewer') ? $this->reviewer : null;

        return [
            'id' => (int) $this->id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'product_name' => $product?->name ?? $this->product_name_snapshot,
            'product_code' => $product?->item_code ?? $this->item_code_snapshot,
            'from_stock_location_id' => (int) $this->from_stock_location_id,
            'from_location_name' => $from?->name,
            'from_location_label' => $from?->label(),
            'to_stock_location_id' => (int) $this->to_stock_location_id,
            'to_location_name' => $to?->name,
            'to_location_label' => $to?->label(),
            'quantity_pieces' => (int) $this->quantity_pieces,
            'reason' => $this->reason,
            'status' => $this->status,
            'requested_by' => [
                'id' => (int) $this->requested_by,
                'name' => $requester?->name,
                'username' => $requester?->username,
            ],
            'reviewed_by' => $this->reviewed_by !== null ? [
                'id' => (int) $this->reviewed_by,
                'name' => $reviewer?->name,
                'username' => $reviewer?->username,
            ] : null,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_reason' => $this->review_reason,
            'stock_transfer_id' => $this->stock_transfer_id !== null
                ? (int) $this->stock_transfer_id
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
