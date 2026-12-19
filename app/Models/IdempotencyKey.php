<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdempotencyKey extends Model
{
    use BelongsToStore;

    public const OP_UNIFIED_PRODUCT_CREATE = 'admin.products.unified_create';

    public const OP_ORDER_CREATE = 'orders.create';

    public const OP_ORDER_CONFIRM = 'orders.confirm';

    public const OP_ORDER_REVISE = 'orders.revise';

    public const OP_ORDER_CANCEL = 'orders.cancel';

    public const OP_DRAFT_HOLD_LINE = 'orders.hold_line';

    public const OP_DRAFT_HOLD_REACQUIRE = 'orders.hold_reacquire';

    public const OP_ORDER_FINALIZE = 'orders.finalize';

    public const OP_RETURN_CREATE = 'returns.create';

    public const OP_RETURN_REFUND = 'returns.refund';

    public const OP_RETURN_INSPECT = 'returns.inspect';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'actor_id',
        'operation',
        'idempotency_key',
        'payload_hash',
        'resource_type',
        'resource_id',
        'receipt_id',
    ];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'resource_id' => 'integer',
            'receipt_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
