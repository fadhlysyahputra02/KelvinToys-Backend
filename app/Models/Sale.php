<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Sale extends Model
{
    use BelongsToStore;

    public const METHOD_CASH = 'cash';

    public const METHOD_TRANSFER = 'transfer';

    public const METHOD_MIXED = 'mixed';

    protected $fillable = [
        'store_id',
        'sale_number',
        'order_id',
        'sales_owner_id',
        'sales_owner_name_snapshot',
        'finalized_by',
        'customer_id',
        'customer_type',
        'customer_name_snapshot',
        'gross_total',
        'discount_total',
        'net_total',
        'cost_total',
        'gross_profit',
        'payment_method',
        'transfer_amount',
        'cash_tendered',
        'cash_applied',
        'change_amount',
        'transfer_reference',
        'paid_at',
        'finalized_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'sales_owner_id' => 'integer',
            'finalized_by' => 'integer',
            'customer_id' => 'integer',
            'gross_total' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'net_total' => 'decimal:2',
            'cost_total' => 'decimal:2',
            'gross_profit' => 'decimal:2',
            'transfer_amount' => 'decimal:2',
            'cash_tendered' => 'decimal:2',
            'cash_applied' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function salesOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_owner_id');
    }

    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class)->orderBy('id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(SalePayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class)->orderBy('id');
    }

    /**
     * Explicit serializer: cost_total, gross_profit, and item costs are NEVER exposed when $includeCost is false.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeCost = false, bool $includeItems = false): array
    {
        $data = [
            'id' => $this->id,
            'sale_number' => $this->sale_number,
            'order_id' => (int) $this->order_id,
            'sales_owner' => $this->relationLoaded('salesOwner') && $this->salesOwner ? [
                'id' => $this->salesOwner->id,
                'name' => $this->salesOwner->name,
                'username' => $this->salesOwner->username,
            ] : ['id' => (int) $this->sales_owner_id],
            'finalized_by' => $this->relationLoaded('finalizer') && $this->finalizer ? [
                'id' => $this->finalizer->id,
                'name' => $this->finalizer->name,
                'username' => $this->finalizer->username,
            ] : ['id' => (int) $this->finalized_by],
            'customer_id' => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customer_type' => $this->customer_type,
            'customer_name_snapshot' => $this->customer_name_snapshot,
            'gross_total' => (string) $this->gross_total,
            'discount_total' => (string) $this->discount_total,
            'net_total' => (string) $this->net_total,
            'payment' => [
                'payment_method' => $this->payment_method,
                'transfer_amount' => (string) $this->transfer_amount,
                'cash_tendered' => (string) $this->cash_tendered,
                'cash_applied' => (string) $this->cash_applied,
                'change_amount' => (string) $this->change_amount,
                'transfer_reference' => $this->transfer_reference,
                'paid_at' => $this->paid_at?->toIso8601String(),
            ],
            'notes' => $this->notes,
            'finalized_at' => $this->finalized_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($includeCost) {
            $data['cost_total'] = (string) $this->cost_total;
            $data['gross_profit'] = (string) $this->gross_profit;
        }

        if ($includeItems && $this->relationLoaded('items')) {
            $data['items'] = $this->items->map(
                fn (SaleItem $item): array => $item->toApiArray($includeCost)
            )->all();
        }

        return $data;
    }
}
