<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use BelongsToStore;

    public const BUCKET_SELLABLE = 'sellable';

    public const BUCKET_UNSELLABLE = 'unsellable';

    public const BUCKET_RETURN_PENDING_INSPECTION = 'return_pending_inspection';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'product_id',
        'stock_location_id',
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
