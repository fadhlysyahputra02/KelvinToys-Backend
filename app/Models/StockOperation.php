<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOperation extends Model
{
    use BelongsToStore;

    public const TYPE_MARK_UNSELLABLE = 'mark_unsellable';

    public const TYPE_RECEIVE_UNSELLABLE = 'receive_unsellable';

    public const TYPE_RESTORE_SELLABLE = 'restore_sellable';

    public const TYPE_WRITE_OFF_UNSELLABLE = 'write_off_unsellable';

    public const TYPE_STOCK_ADJUSTMENT = 'stock_adjustment';

    public const ALL_TYPES = [
        self::TYPE_MARK_UNSELLABLE,
        self::TYPE_RECEIVE_UNSELLABLE,
        self::TYPE_RESTORE_SELLABLE,
        self::TYPE_WRITE_OFF_UNSELLABLE,
        self::TYPE_STOCK_ADJUSTMENT,
    ];

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id',
        'operation_number',
        'operation_type',
        'product_id',
        'stock_location_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'stock_bucket',
        'input_quantity',
        'input_unit',
        'snapshot_pieces_per_box',
        'total_pieces',
        'counted_physical_qty',
        'system_balance_before',
        'system_balance_after',
        'delta_pieces',
        'no_op',
        'reason',
        'external_reference',
        'correction_of_operation_id',
        'idempotency_key',
        'payload_hash',
        'actor_id',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'input_quantity' => 'integer',
            'snapshot_pieces_per_box' => 'integer',
            'total_pieces' => 'integer',
            'counted_physical_qty' => 'integer',
            'system_balance_before' => 'integer',
            'system_balance_after' => 'integer',
            'delta_pieces' => 'integer',
            'no_op' => 'boolean',
            'correction_of_operation_id' => 'integer',
            'posted_at' => 'datetime',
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

    public function correctionOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'correction_of_operation_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'reference_id')
            ->where('reference_type', 'stock_operation')
            ->orderBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $includeMovements = false): array
    {
        $data = [
            'id' => $this->id,
            'operation_number' => $this->operation_number,
            'operation_type' => $this->operation_type,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'stock_location_id' => $this->stock_location_id !== null ? (int) $this->stock_location_id : null,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'product' => $this->relationLoaded('product') && $this->product ? [
                'id' => $this->product->id,
                'item_code' => $this->product->item_code,
                'name' => $this->product->name,
            ] : null,
            'stock_bucket' => $this->stock_bucket,
            'input_quantity' => $this->input_quantity !== null ? (int) $this->input_quantity : null,
            'input_unit' => $this->input_unit,
            'snapshot_pieces_per_box' => $this->snapshot_pieces_per_box !== null ? (int) $this->snapshot_pieces_per_box : null,
            'total_pieces' => (int) $this->total_pieces,
            'counted_physical_qty' => $this->counted_physical_qty !== null ? (int) $this->counted_physical_qty : null,
            'system_balance_before' => $this->system_balance_before !== null ? (int) $this->system_balance_before : null,
            'system_balance_after' => $this->system_balance_after !== null ? (int) $this->system_balance_after : null,
            'delta_pieces' => $this->delta_pieces !== null ? (int) $this->delta_pieces : null,
            'no_op' => (bool) $this->no_op,
            'reason' => $this->reason,
            'external_reference' => $this->external_reference,
            'correction_of_operation_id' => $this->correction_of_operation_id !== null ? (int) $this->correction_of_operation_id : null,
            'actor' => $this->relationLoaded('actor') && $this->actor ? [
                'id' => $this->actor->id,
                'name' => $this->actor->name,
                'username' => $this->actor->username,
            ] : ['id' => $this->actor_id],
            'posted_at' => $this->posted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($includeMovements && $this->relationLoaded('movements')) {
            $data['movements'] = $this->movements->map(
                fn (StockMovement $movement): array => $movement->toApiArray()
            )->all();
        }

        return $data;
    }
}
