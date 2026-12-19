<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use BelongsToStore;

    public const UNIT_PCS = 'pcs';

    public const UNIT_BOX = 'box';

    protected $fillable = [
        'store_id',
        'order_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'input_quantity',
        'input_unit',
        'snapshot_pieces_per_box',
        'total_pieces',
        'unit_price_snapshot',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'product_id' => 'integer',
            'input_quantity' => 'integer',
            'snapshot_pieces_per_box' => 'integer',
            'total_pieces' => 'integer',
            'unit_price_snapshot' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
            'product_id' => (int) $this->product_id,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'input_quantity' => (int) $this->input_quantity,
            'input_unit' => $this->input_unit,
            'snapshot_pieces_per_box' => (int) $this->snapshot_pieces_per_box,
            'total_pieces' => (int) $this->total_pieces,
            'unit_price_snapshot' => (string) $this->unit_price_snapshot,
            'line_total' => (string) $this->line_total,
        ];
    }
}
