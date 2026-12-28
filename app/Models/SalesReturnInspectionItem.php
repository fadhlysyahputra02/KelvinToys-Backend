<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnInspectionItem extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'sales_return_inspection_id',
        'sales_return_item_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'sellable_pieces',
        'unsellable_pieces',
        'condition_notes',
    ];

    protected function casts(): array
    {
        return [
            'sales_return_inspection_id' => 'integer',
            'sales_return_item_id' => 'integer',
            'product_id' => 'integer',
            'sellable_pieces' => 'integer',
            'unsellable_pieces' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(SalesReturnInspection::class, 'sales_return_inspection_id');
    }

    public function returnItem(): BelongsTo
    {
        return $this->belongsTo(SalesReturnItem::class, 'sales_return_item_id');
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
            'sales_return_item_id' => (int) $this->sales_return_item_id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'sellable_pieces' => (int) $this->sellable_pieces,
            'unsellable_pieces' => (int) $this->unsellable_pieces,
            'condition_notes' => $this->condition_notes,
        ];
    }
}
