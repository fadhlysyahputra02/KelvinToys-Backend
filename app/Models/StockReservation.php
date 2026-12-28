<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReservation extends Model
{
    use BelongsToStore;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RELEASED = 'released';

    public const STATUS_FULFILLED = 'fulfilled';

    protected $fillable = [
        'store_id',
        'order_id',
        'order_item_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'owner_id',
        'reserved_pieces',
        'status',
        'released_at',
        'released_by',
        'release_reason',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'order_item_id' => 'integer',
            'product_id' => 'integer',
            'owner_id' => 'integer',
            'reserved_pieces' => 'integer',
            'released_at' => 'datetime',
            'released_by' => 'integer',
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

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
