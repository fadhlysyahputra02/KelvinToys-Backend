<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alokasi qty satu baris pesanan (atau hold draft) ke satu lokasi stok.
 *
 * Siklus status: held (hold draft) -> reserved (pesanan confirmed) ->
 * consumed (finalized/terjual); held/reserved -> released/expired bila
 * pesanan dibatalkan/direvisi/hold kedaluwarsa. Finalisasi TIDAK
 * mengurangi stok fisik: pengurangan terjadi saat checklist lokasi
 * alokasi ini lengkap, dicatat di deducted_pieces (tepat sekali).
 * returned_pieces mencatat qty retur terinspeksi sellable yang sudah
 * ditangani terhadap alokasi ini; return_offset_pieces bagian retur
 * yang kembali sebelum checklist lengkap (reservasi dilepas tanpa
 * menambah stok fisik, checklist tidak mengurangi bagian itu).
 */
class OrderItemStockAllocation extends Model
{
    use BelongsToStore;

    public const STATUS_HELD = 'held';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_RELEASED = 'released';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'store_id',
        'order_id',
        'order_item_id',
        'stock_hold_id',
        'product_id',
        'stock_location_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'location_name_snapshot',
        'location_type_snapshot',
        'quantity_pieces',
        'returned_pieces',
        'deducted_pieces',
        'return_offset_pieces',
        'deducted_at',
        'deducted_by',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'order_id' => 'integer',
            'order_item_id' => 'integer',
            'stock_hold_id' => 'integer',
            'product_id' => 'integer',
            'stock_location_id' => 'integer',
            'quantity_pieces' => 'integer',
            'returned_pieces' => 'integer',
            'deducted_pieces' => 'integer',
            'return_offset_pieces' => 'integer',
            'deducted_by' => 'integer',
            'deducted_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function stockHold(): BelongsTo
    {
        return $this->belongsTo(StockHold::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    /**
     * Qty yang masih harus berkurang dari stok fisik lokasi ini saat
     * checklist lengkap (belum terkurangi dan belum ter-offset retur).
     */
    public function remainingDeductionPieces(): int
    {
        return max(0, (int) $this->quantity_pieces
            - (int) $this->deducted_pieces
            - (int) $this->return_offset_pieces);
    }

    public function scopeActiveHold(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_HELD);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $location = $this->relationLoaded('stockLocation') ? $this->stockLocation : null;

        return [
            'id' => (int) $this->id,
            'stock_location_id' => (int) $this->stock_location_id,
            'location_name' => $location?->name ?? $this->location_name_snapshot,
            'location_type' => $location?->type ?? $this->location_type_snapshot,
            'location_label' => $location?->label() ?? (
                $this->location_type_snapshot === StockLocation::TYPE_STORE
                    ? 'Stock Gudang Store'
                    : 'Stock Gudang Luar '.$this->location_name_snapshot
            ),
            'quantity_pieces' => (int) $this->quantity_pieces,
            'returned_pieces' => (int) $this->returned_pieces,
            'deducted_pieces' => (int) $this->deducted_pieces,
            'return_offset_pieces' => (int) $this->return_offset_pieces,
            'remaining_deduction_pieces' => $this->remainingDeductionPieces(),
            'stock_deducted' => $this->remainingDeductionPieces() === 0
                && ((int) $this->deducted_pieces > 0 || (int) $this->return_offset_pieces > 0),
            'deducted_at' => $this->deducted_at?->toIso8601String(),
            'status' => $this->status,
        ];
    }
}
