<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnItem extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'sales_return_id',
        'sale_item_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'sold_pieces',
        'returned_pieces',
        'inspected_pieces',
        'sellable_restored_pieces',
        'unsellable_pieces',
        'gross_return_amount',
        'discount_allocated',
        'net_refund_amount',
        'unit_cost_snapshot',
        'cost_reversal_amount',
    ];

    protected function casts(): array
    {
        return [
            'sales_return_id' => 'integer',
            'sale_item_id' => 'integer',
            'product_id' => 'integer',
            'sold_pieces' => 'integer',
            'returned_pieces' => 'integer',
            'inspected_pieces' => 'integer',
            'sellable_restored_pieces' => 'integer',
            'unsellable_pieces' => 'integer',
            'gross_return_amount' => 'decimal:2',
            'discount_allocated' => 'decimal:2',
            'net_refund_amount' => 'decimal:2',
            'unit_cost_snapshot' => 'decimal:2',
            'cost_reversal_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function remainingPendingPieces(): int
    {
        return max(0, (int) $this->returned_pieces - (int) $this->inspected_pieces);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeCost = false): array
    {
        $data = [
            'id' => $this->id,
            'sale_item_id' => (int) $this->sale_item_id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'sold_pieces' => (int) $this->sold_pieces,
            'returned_pieces' => (int) $this->returned_pieces,
            'inspected_pieces' => (int) $this->inspected_pieces,
            'pending_inspection_pieces' => $this->remainingPendingPieces(),
            'sellable_restored_pieces' => (int) $this->sellable_restored_pieces,
            'unsellable_pieces' => (int) $this->unsellable_pieces,
            'gross_return_amount' => (string) $this->gross_return_amount,
            'discount_allocated' => (string) $this->discount_allocated,
            'net_refund_amount' => (string) $this->net_refund_amount,
        ];

        if ($includeCost) {
            $data['unit_cost_snapshot'] = (string) $this->unit_cost_snapshot;
            $data['cost_reversal_amount'] = (string) $this->cost_reversal_amount;
        }

        return $data;
    }
}
