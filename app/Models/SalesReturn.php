<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SalesReturn extends Model
{
    use BelongsToStore;

    public const STATUS_POSTED = 'posted';

    public const INSPECTION_PENDING = 'pending';

    public const INSPECTION_PARTIAL = 'partial';

    public const INSPECTION_COMPLETED = 'completed';

    public const REFUND_NOT_REQUIRED = 'not_required';

    public const REFUND_PENDING = 'pending';

    public const REFUND_SETTLED = 'settled';

    protected $fillable = [
        'store_id',
        'return_number',
        'sale_id',
        'order_id',
        'sales_owner_id',
        'sales_owner_name_snapshot',
        'customer_id',
        'customer_type',
        'customer_name_snapshot',
        'reason',
        'notes',
        'status',
        'inspection_status',
        'refund_status',
        'gross_return_total',
        'discount_allocated_total',
        'refund_due',
        'refund_paid',
        'cost_reversal_total',
        'total_returned_pieces',
        'total_inspected_pieces',
        'total_sellable_restored_pieces',
        'total_unsellable_pieces',
        'version',
        'created_by',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'order_id' => 'integer',
            'sales_owner_id' => 'integer',
            'customer_id' => 'integer',
            'gross_return_total' => 'decimal:2',
            'discount_allocated_total' => 'decimal:2',
            'refund_due' => 'decimal:2',
            'refund_paid' => 'decimal:2',
            'cost_reversal_total' => 'decimal:2',
            'total_returned_pieces' => 'integer',
            'total_inspected_pieces' => 'integer',
            'total_sellable_restored_pieces' => 'integer',
            'total_unsellable_pieces' => 'integer',
            'version' => 'integer',
            'created_by' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function salesOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_owner_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class)->orderBy('id');
    }

    public function refund(): HasOne
    {
        return $this->hasOne(SalesReturnRefund::class);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(SalesReturnInspection::class)->orderBy('id');
    }

    public function isOverallCompleted(): bool
    {
        return $this->inspection_status === self::INSPECTION_COMPLETED
            && in_array($this->refund_status, [self::REFUND_SETTLED, self::REFUND_NOT_REQUIRED], true);
    }

    public function pendingRefundAmount(): string
    {
        if ($this->refund_status !== self::REFUND_PENDING) {
            return '0.00';
        }

        $due = (int) round(((float) $this->refund_due) * 100);
        $paid = (int) round(((float) $this->refund_paid) * 100);

        return number_format(max(0, $due - $paid) / 100, 2, '.', '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeCost = false, bool $includeDetails = false): array
    {
        $salesName = $this->sales_owner_name_snapshot
            ?? ($this->relationLoaded('salesOwner') && $this->salesOwner ? $this->salesOwner->name : null);

        $data = [
            'id' => $this->id,
            'return_number' => $this->return_number,
            'sale_id' => (int) $this->sale_id,
            'order_id' => (int) $this->order_id,
            'sale_number' => $this->relationLoaded('sale') && $this->sale ? $this->sale->sale_number : null,
            'sales_owner' => [
                'id' => (int) $this->sales_owner_id,
                'name' => $salesName,
            ],
            'created_by' => $this->relationLoaded('creator') && $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
                'username' => $this->creator->username,
            ] : ['id' => (int) $this->created_by],
            'customer_id' => $this->customer_id !== null ? (int) $this->customer_id : null,
            'customer_type' => $this->customer_type,
            'customer_name_snapshot' => $this->customer_name_snapshot,
            'reason' => $this->reason,
            'notes' => $this->notes,
            'status' => $this->status,
            'inspection_status' => $this->inspection_status,
            'refund_status' => $this->refund_status,
            'overall_status' => $this->isOverallCompleted() ? 'completed' : 'open',
            'gross_return_total' => (string) $this->gross_return_total,
            'discount_allocated_total' => (string) $this->discount_allocated_total,
            'refund_due' => (string) $this->refund_due,
            'refund_paid' => (string) $this->refund_paid,
            'pending_refund' => $this->pendingRefundAmount(),
            'total_returned_pieces' => (int) $this->total_returned_pieces,
            'total_inspected_pieces' => (int) $this->total_inspected_pieces,
            'total_pending_inspection_pieces' => max(0, (int) $this->total_returned_pieces - (int) $this->total_inspected_pieces),
            'total_sellable_restored_pieces' => (int) $this->total_sellable_restored_pieces,
            'total_unsellable_pieces' => (int) $this->total_unsellable_pieces,
            'version' => (int) $this->version,
            'posted_at' => $this->posted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($includeCost) {
            $data['cost_reversal_total'] = (string) $this->cost_reversal_total;
        }

        if ($includeDetails) {
            $data['items'] = $this->relationLoaded('items')
                ? $this->items->map(fn (SalesReturnItem $item): array => $item->toApiArray($includeCost))->all()
                : [];
            $data['refund'] = $this->relationLoaded('refund') && $this->refund
                ? $this->refund->toApiArray()
                : null;
            $data['inspections'] = $this->relationLoaded('inspections')
                ? $this->inspections->map(fn (SalesReturnInspection $insp): array => $insp->toApiArray())->all()
                : [];
        }

        return $data;
    }
}
