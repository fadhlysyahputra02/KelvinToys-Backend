<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengajuan perubahan qty oleh admin gudang yang wajib disetujui
 * admin utama: koreksi Edit Qty gudang luar, selisih checklist
 * penerimaan gudang luar dari Store, atau selisih checklist
 * penyerahan mutasi.
 * Selama status pending stok belum berubah sama sekali.
 */
class QtyChangeApproval extends Model
{
    use BelongsToStore;

    public const TYPE_STOCK_CORRECTION = 'stock_correction';
    public const TYPE_SUPPLIER_RECEIPT = 'supplier_receipt';
    public const TYPE_MUTATION_HANDOVER = 'mutation_handover';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'store_id', 'type', 'status', 'stock_location_id', 'product_id',
        'stock_transfer_order_id', 'quantity_before', 'quantity_requested',
        'items', 'reason', 'review_note', 'requested_by', 'reviewed_by',
        'reviewed_at', 'pending_key',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'stock_location_id' => 'integer',
            'product_id' => 'integer',
            'stock_transfer_order_id' => 'integer',
            'quantity_before' => 'integer',
            'quantity_requested' => 'integer',
            'items' => 'array',
            'requested_by' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'stock_location_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function transferOrder(): BelongsTo
    {
        return $this->belongsTo(StockTransferOrder::class, 'stock_transfer_order_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_STOCK_CORRECTION => 'Koreksi Qty Gudang',
            self::TYPE_SUPPLIER_RECEIPT => 'Penerimaan Gudang Luar dari Store',
            self::TYPE_MUTATION_HANDOVER => 'Penyerahan Mutasi ke Store',
            default => $this->type,
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Menunggu persetujuan Admin Utama',
            self::STATUS_APPROVED => 'Disetujui',
            self::STATUS_REJECTED => 'Ditolak',
            default => $this->status,
        };
    }

    /** Baris item ternormalisasi untuk tampilan: sebelum/rencana -> diajukan. */
    public function itemLines(): array
    {
        return collect($this->items ?? [])->map(function (array $item): array {
            $before = (int) ($item['quantity_before'] ?? 0);
            $requested = (int) ($item['quantity_requested'] ?? 0);

            return [
                'item_id' => isset($item['item_id']) ? (int) $item['item_id'] : null,
                'product_id' => isset($item['product_id']) ? (int) $item['product_id'] : null,
                'product_code' => (string) ($item['product_code'] ?? ''),
                'product_name' => (string) ($item['product_name'] ?? ''),
                'quantity_before' => $before,
                'quantity_requested' => $requested,
                'delta_pieces' => $requested - $before,
                'discrepancy_note' => $item['discrepancy_note'] ?? null,
            ];
        })->values()->all();
    }

    public function summary(): string
    {
        $lines = collect($this->itemLines())->map(function (array $item): string {
            $delta = $item['delta_pieces'];
            $signed = $delta > 0 ? "+{$delta}" : (string) $delta;

            return "{$item['product_name']} ({$item['product_code']}) "
                ."{$item['quantity_before']} -> {$item['quantity_requested']} pcs (selisih {$signed})";
        })->implode('; ');

        $where = $this->stockLocation?->label() ?? 'Gudang luar';
        $transfer = $this->stock_transfer_order_id !== null
            ? " transfer #{$this->stock_transfer_order_id}"
            : '';

        return "{$this->typeLabel()}{$transfer} di {$where}: {$lines}. Alasan: {$this->reason}";
    }

    private function userArray(?User $u, ?int $id): ?array
    {
        return $id === null ? null : ['id' => $id, 'name' => $u?->name, 'username' => $u?->username];
    }

    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'type' => $this->type,
            'type_label' => $this->typeLabel(),
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'stock_location_id' => (int) $this->stock_location_id,
            'stock_location_name' => $this->stockLocation?->name,
            'stock_location_label' => $this->stockLocation?->label(),
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'stock_transfer_order_id' => $this->stock_transfer_order_id !== null
                ? (int) $this->stock_transfer_order_id : null,
            'quantity_before' => $this->quantity_before !== null ? (int) $this->quantity_before : null,
            'quantity_requested' => $this->quantity_requested !== null ? (int) $this->quantity_requested : null,
            'delta_pieces' => ($this->quantity_before !== null && $this->quantity_requested !== null)
                ? (int) $this->quantity_requested - (int) $this->quantity_before : null,
            'items' => $this->itemLines(),
            'reason' => $this->reason,
            'review_note' => $this->review_note,
            'requested_by' => $this->userArray($this->requester, (int) $this->requested_by),
            'reviewed_by' => $this->userArray($this->reviewer, $this->reviewed_by !== null ? (int) $this->reviewed_by : null),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'summary' => $this->summary(),
            'stock_changed' => $this->status === self::STATUS_APPROVED,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
