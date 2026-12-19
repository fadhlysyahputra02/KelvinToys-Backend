<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnRefund extends Model
{
    use BelongsToStore;

    public const METHOD_CASH = 'cash';

    public const METHOD_TRANSFER = 'transfer';

    public const METHOD_MIXED = 'mixed';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'refund_number',
        'sales_return_id',
        'refund_method',
        'amount_total',
        'cash_amount',
        'transfer_amount',
        'transfer_reference',
        'notes',
        'recorded_by',
        'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'sales_return_id' => 'integer',
            'amount_total' => 'decimal:2',
            'cash_amount' => 'decimal:2',
            'transfer_amount' => 'decimal:2',
            'recorded_by' => 'integer',
            'settled_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'refund_number' => $this->refund_number,
            'sales_return_id' => (int) $this->sales_return_id,
            'refund_method' => $this->refund_method,
            'amount_total' => (string) $this->amount_total,
            'cash_amount' => (string) $this->cash_amount,
            'transfer_amount' => (string) $this->transfer_amount,
            'transfer_reference' => $this->transfer_reference,
            'notes' => $this->notes,
            'recorded_by' => $this->relationLoaded('recorder') && $this->recorder ? [
                'id' => $this->recorder->id,
                'name' => $this->recorder->name,
                'username' => $this->recorder->username,
            ] : ['id' => (int) $this->recorded_by],
            'settled_at' => $this->settled_at?->toIso8601String(),
        ];
    }
}
