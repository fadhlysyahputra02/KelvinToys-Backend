<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReceiptItem extends Model
{
    use BelongsToStore;

    public const UNIT_PCS = 'pcs';

    public const UNIT_BOX = 'box';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'stock_receipt_id',
        'product_id',
        'stock_location_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'input_quantity',
        'input_unit',
        'snapshot_pieces_per_box',
        'total_pieces',
        'unit_cost_piece',
        'line_total_cost',
        'set_as_latest_cost',
    ];

    protected function casts(): array
    {
        return [
            'input_quantity' => 'integer',
            'snapshot_pieces_per_box' => 'integer',
            'total_pieces' => 'integer',
            'unit_cost_piece' => 'decimal:2',
            'line_total_cost' => 'decimal:2',
            'set_as_latest_cost' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(StockReceipt::class, 'stock_receipt_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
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
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'product' => $this->relationLoaded('product') && $this->product ? [
                'id' => $this->product->id,
                'item_code' => $this->product->item_code,
                'name' => $this->product->name,
            ] : null,
            'input_quantity' => (int) $this->input_quantity,
            'input_unit' => $this->input_unit,
            'snapshot_pieces_per_box' => (int) $this->snapshot_pieces_per_box,
            'total_pieces' => (int) $this->total_pieces,
            'unit_cost_piece' => (string) $this->unit_cost_piece,
            'line_total_cost' => (string) $this->line_total_cost,
            'set_as_latest_cost' => (bool) $this->set_as_latest_cost,
        ];
    }
}
