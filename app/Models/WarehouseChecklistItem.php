<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseChecklistItem extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_id',
        'warehouse_checklist_id',
        'order_item_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'input_quantity',
        'input_unit',
        'snapshot_pieces_per_box',
        'total_pieces',
        'is_checked',
        'checked_by',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'warehouse_checklist_id' => 'integer',
            'order_item_id' => 'integer',
            'product_id' => 'integer',
            'input_quantity' => 'integer',
            'snapshot_pieces_per_box' => 'integer',
            'total_pieces' => 'integer',
            'is_checked' => 'boolean',
            'checked_by' => 'integer',
            'checked_at' => 'datetime',
        ];
    }

    public function checklist(): BelongsTo
    {
        return $this->belongsTo(WarehouseChecklist::class, 'warehouse_checklist_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /**
     * Payload item checklist gudang. Sengaja tanpa harga/modal: gudang
     * hanya perlu tahu barang dan qty yang harus diambil.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'input_quantity' => (int) $this->input_quantity,
            'input_unit' => $this->input_unit,
            'snapshot_pieces_per_box' => (int) $this->snapshot_pieces_per_box,
            'total_pieces' => (int) $this->total_pieces,
            'is_checked' => (bool) $this->is_checked,
            'checked_by' => $this->relationLoaded('checker') && $this->checker ? [
                'id' => (int) $this->checker->id,
                'name' => $this->checker->name,
                'username' => $this->checker->username,
            ] : ($this->checked_by !== null ? ['id' => (int) $this->checked_by] : null),
            'checked_at' => $this->checked_at?->toIso8601String(),
        ];
    }
}
