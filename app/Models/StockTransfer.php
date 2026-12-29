<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Transfer stok antar lokasi di dalam satu store: transfer admin
 * utama dua arah (store <-> gudang luar), tambah/edit naik qty
 * admin_gudang (store -> gudang luarnya), dan pengajuan admin_gudang
 * yang disetujui admin utama (gudang luar -> store); stok gudang
 * luar adalah pindahan dari store, bukan stok baru. Atomik: qty
 * fisik asal berkurang dan
 * tujuan bertambah dalam transaksi yang sama, tidak melebihi stok
 * tersedia asal (fisik - reservasi - hold). Dua baris stock_movements
 * (transfer_out/transfer_in) mereferensikan transfer ini.
 */
class StockTransfer extends Model
{
    use BelongsToStore;

    /** Arah transfer admin utama: lokasi store -> gudang luar (perilaku lama/default). */
    public const DIRECTION_STORE_TO_WAREHOUSE = 'store_to_warehouse';

    /** Arah transfer admin utama: gudang luar -> lokasi store (tarik/turunkan stok). */
    public const DIRECTION_WAREHOUSE_TO_STORE = 'warehouse_to_store';

    /** @var list<string> */
    public const DIRECTIONS = [
        self::DIRECTION_STORE_TO_WAREHOUSE,
        self::DIRECTION_WAREHOUSE_TO_STORE,
    ];

    protected $fillable = [
        'store_id',
        'product_id',
        'item_code_snapshot',
        'product_name_snapshot',
        'from_stock_location_id',
        'to_stock_location_id',
        'quantity_pieces',
        'from_balance_before',
        'from_balance_after',
        'to_balance_before',
        'to_balance_after',
        'reason',
        'actor_id',
        'idempotency_key',
        'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'product_id' => 'integer',
            'from_stock_location_id' => 'integer',
            'to_stock_location_id' => 'integer',
            'quantity_pieces' => 'integer',
            'from_balance_before' => 'integer',
            'from_balance_after' => 'integer',
            'to_balance_before' => 'integer',
            'to_balance_after' => 'integer',
            'actor_id' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function fromStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'from_stock_location_id');
    }

    public function toStockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'to_stock_location_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Arah transfer diturunkan dari tipe lokasi asal/tujuan:
     * store -> external = store_to_warehouse, external -> store =
     * warehouse_to_store. Null bila relasi lokasi belum dimuat atau
     * kombinasinya di luar dua arah itu.
     */
    public function direction(): ?string
    {
        $from = $this->relationLoaded('fromStockLocation') ? $this->fromStockLocation : null;
        $to = $this->relationLoaded('toStockLocation') ? $this->toStockLocation : null;
        if ($from === null || $to === null) {
            return null;
        }
        if ($from->isStore() && $to->isExternal()) {
            return self::DIRECTION_STORE_TO_WAREHOUSE;
        }
        if ($from->isExternal() && $to->isStore()) {
            return self::DIRECTION_WAREHOUSE_TO_STORE;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => (int) $this->id,
            'product_id' => $this->product_id !== null ? (int) $this->product_id : null,
            'item_code_snapshot' => $this->item_code_snapshot,
            'product_name_snapshot' => $this->product_name_snapshot,
            'product' => $this->relationLoaded('product') && $this->product ? [
                'id' => (int) $this->product->id,
                'item_code' => $this->product->item_code,
                'name' => $this->product->name,
            ] : null,
            'from_stock_location_id' => (int) $this->from_stock_location_id,
            'from_stock_location' => $this->relationLoaded('fromStockLocation') && $this->fromStockLocation
                ? $this->fromStockLocation->toApiArray()
                : ['id' => (int) $this->from_stock_location_id],
            'to_stock_location_id' => (int) $this->to_stock_location_id,
            'to_stock_location' => $this->relationLoaded('toStockLocation') && $this->toStockLocation
                ? $this->toStockLocation->toApiArray()
                : ['id' => (int) $this->to_stock_location_id],
            'direction' => $this->direction(),
            'quantity_pieces' => (int) $this->quantity_pieces,
            'from_balance_before' => (int) $this->from_balance_before,
            'from_balance_after' => (int) $this->from_balance_after,
            'to_balance_before' => (int) $this->to_balance_before,
            'to_balance_after' => (int) $this->to_balance_after,
            'reason' => $this->reason,
            'actor' => $this->relationLoaded('actor') && $this->actor ? [
                'id' => (int) $this->actor->id,
                'name' => $this->actor->name,
                'username' => $this->actor->username,
            ] : ['id' => (int) $this->actor_id],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
