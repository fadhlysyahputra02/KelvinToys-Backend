<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockReceipt extends Model
{
    use BelongsToStore;

    public const TYPE_INITIAL_STOCK = 'initial_stock';

    public const TYPE_RESTOCK = 'restock';

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'receipt_number',
        'type',
        'idempotency_key',
        'payload_hash',
        'notes',
        'created_by',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockReceiptItem::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeItems = false): array
    {
        $data = [
            'id' => $this->id,
            'receipt_number' => $this->receipt_number,
            'type' => $this->type,
            'notes' => $this->notes,
            'created_by' => $this->relationLoaded('creator') && $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
                'username' => $this->creator->username,
            ] : ['id' => $this->created_by],
            'posted_at' => $this->posted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($includeItems && $this->relationLoaded('items')) {
            $data['items'] = $this->items->map(
                fn (StockReceiptItem $item): array => $item->toApiArray()
            )->all();
        }

        return $data;
    }
}
