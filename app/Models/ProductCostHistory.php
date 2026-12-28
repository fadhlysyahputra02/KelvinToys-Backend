<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductCostHistory extends Model
{
    use BelongsToStore;

    public const SOURCE_INITIAL_STOCK = 'initial_stock';

    public const SOURCE_RESTOCK = 'restock';

    public const SOURCE_MANUAL_ADJUSTMENT = 'manual_adjustment';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'cost_before',
        'cost_after',
        'change_source',
        'reference_type',
        'reference_id',
        'reason',
        'actor_id',
    ];

    protected function casts(): array
    {
        return [
            'cost_before' => 'decimal:2',
            'cost_after' => 'decimal:2',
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
            'product_id' => $this->product_id,
            'cost_before' => $this->cost_before !== null ? (string) $this->cost_before : null,
            'cost_after' => (string) $this->cost_after,
            'change_source' => $this->change_source,
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id !== null ? (int) $this->reference_id : null,
            'reason' => $this->reason,
            'actor' => $this->relationLoaded('actor') && $this->actor ? [
                'id' => $this->actor->id,
                'name' => $this->actor->name,
                'username' => $this->actor->username,
            ] : ['id' => $this->actor_id],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
