<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_id',
        'sale_id',
        'order_item_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'input_quantity',
        'input_unit',
        'snapshot_pieces_per_box',
        'total_pieces',
        'unit_price_snapshot',
        'gross_line_amount',
        'discount_amount',
        'net_line_amount',
        'unit_cost_snapshot',
        'line_cost_total',
        'line_gross_profit',
    ];

    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'order_item_id' => 'integer',
            'product_id' => 'integer',
            'input_quantity' => 'integer',
            'snapshot_pieces_per_box' => 'integer',
            'total_pieces' => 'integer',
            'unit_price_snapshot' => 'decimal:2',
            'gross_line_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'net_line_amount' => 'decimal:2',
            'unit_cost_snapshot' => 'decimal:2',
            'line_cost_total' => 'decimal:2',
            'line_gross_profit' => 'decimal:2',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeCost = false): array
    {
        $data = [
            'id' => $this->id,
            'order_item_id' => (int) $this->order_item_id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'input_quantity' => (int) $this->input_quantity,
            'input_unit' => $this->input_unit,
            'snapshot_pieces_per_box' => (int) $this->snapshot_pieces_per_box,
            'total_pieces' => (int) $this->total_pieces,
            'unit_price_snapshot' => (string) $this->unit_price_snapshot,
            'gross_line_amount' => (string) $this->gross_line_amount,
            'discount_amount' => (string) $this->discount_amount,
            'net_line_amount' => (string) $this->net_line_amount,
        ];

        if ($includeCost) {
            $data['unit_cost_snapshot'] = (string) $this->unit_cost_snapshot;
            $data['line_cost_total'] = (string) $this->line_cost_total;
            $data['line_gross_profit'] = (string) $this->line_gross_profit;
        }

        return $data;
    }
}
