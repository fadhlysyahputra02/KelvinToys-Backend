<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesReturnInspection extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'inspection_number',
        'sales_return_id',
        'notes',
        'inspected_by',
        'inspected_at',
    ];

    protected function casts(): array
    {
        return [
            'sales_return_id' => 'integer',
            'inspected_by' => 'integer',
            'inspected_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnInspectionItem::class)->orderBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'inspection_number' => $this->inspection_number,
            'sales_return_id' => (int) $this->sales_return_id,
            'notes' => $this->notes,
            'inspected_by' => $this->relationLoaded('inspector') && $this->inspector ? [
                'id' => $this->inspector->id,
                'name' => $this->inspector->name,
                'username' => $this->inspector->username,
            ] : ['id' => (int) $this->inspected_by],
            'inspected_at' => $this->inspected_at?->toIso8601String(),
            'items' => $this->relationLoaded('items')
                ? $this->items->map(fn (SalesReturnInspectionItem $item): array => $item->toApiArray())->all()
                : [],
        ];
    }
}
