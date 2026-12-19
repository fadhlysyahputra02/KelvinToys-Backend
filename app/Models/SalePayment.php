<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalePayment extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_id',
        'sale_id',
        'payment_method',
        'transfer_amount',
        'cash_tendered',
        'cash_applied',
        'change_amount',
        'transfer_reference',
        'paid_at',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'transfer_amount' => 'decimal:2',
            'cash_tendered' => 'decimal:2',
            'cash_applied' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
