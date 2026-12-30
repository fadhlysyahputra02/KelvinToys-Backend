<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use App\Services\StockLocationService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use BelongsToStore;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id',
        'item_code',
        'name',
        'normalized_name',
        'pieces_per_box',
        'selling_price_piece',
        'selling_price_box',
        'is_active',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pieces_per_box' => 'integer',
            'selling_price_piece' => 'decimal:2',
            'selling_price_box' => 'decimal:2',
            'sellable_stock' => 'integer',
            'reserved_stock' => 'integer',
            'unsellable_stock' => 'integer',
            'return_pending_inspection_stock' => 'integer',
            'latest_cost_piece' => 'decimal:2',
            'has_stock_history' => 'boolean',
            'is_active' => 'boolean',
            'version' => 'integer',
            'inventory_revision' => 'integer',
        ];
    }

    public function stockLocationRows(): HasMany
    {
        return $this->hasMany(ProductStockLocation::class);
    }

    public function stockAllocations(): HasMany
    {
        return $this->hasMany(OrderItemStockAllocation::class);
    }

    /**
     * Rincian stok per lokasi: [{id, name, type, label, quantity_pieces,
     * reserved_pieces, held_pieces, available_pieces}], store dulu lalu
     * gudang luar urut dibuat.
     *
     * @return list<array<string, mixed>>
     */
    public function stockLocationsPayload(): array
    {
        return app(StockLocationService::class)->payloadForProduct($this);
    }

    public function activeTemporaryHolds(): HasMany
    {
        return $this->hasMany(StockHold::class)
            ->where('status', StockHold::STATUS_ACTIVE)
            ->where('expires_at', '>', now());
    }

    public function activeTemporaryHeldStock(): int
    {
        if (array_key_exists('temp_reserved_stock', $this->attributes)) {
            return (int) ($this->attributes['temp_reserved_stock'] ?? 0);
        }

        return (int) StockHold::query()
            ->where('product_id', $this->id)
            ->active()
            ->sum('held_pieces');
    }

    public static function normalizeItemCode(string $itemCode): string
    {
        return strtoupper(trim($itemCode));
    }

    public static function normalizeName(string $name): string
    {
        $lower = mb_strtolower(trim($name), 'UTF-8');
        $cleaned = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower) ?? $lower;

        return trim((string) (preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned));
    }

    /**
     * Explicit public-safe serializer. Never exposes internal/fake stock or cost fields.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'item_code' => $this->item_code,
            'name' => $this->name,
            'pieces_per_box' => (int) $this->pieces_per_box,
            'selling_price_piece' => (string) $this->selling_price_piece,
            'selling_price_box' => (string) $this->selling_price_box,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'stock_locations' => $this->stockLocationsPayload(),
            'total_quantity_pieces' => (int) $this->sellable_stock,
            'total_available_pieces' => max(0, $this->availableStock()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    public function availableStock(?int $overrideTempHold = null): int
    {
        $tempHold = $overrideTempHold ?? $this->activeTemporaryHeldStock();

        $transferReserved = $this->relationLoaded('stockLocationRows')
            ? (int) $this->stockLocationRows->sum(fn ($row): int => (int) ($row->transfer_reserved_pieces ?? 0))
            : (int) ProductStockLocation::withoutGlobalScopes()->where('product_id', $this->id)->sum('transfer_reserved_pieces');

        return (int) $this->sellable_stock - (int) $this->reserved_stock - $tempHold - $transferReserved;
    }

    /**
     * Sales-safe inventory summary: includes sellable/reserved/temp_reserved/available stock, never exposes unsellable or cost fields.
     *
     * @return array<string, mixed>
     */
    public function toSalesInventoryArray(): array
    {
        $tempHold = $this->activeTemporaryHeldStock();

        return [
            'id' => $this->id,
            'item_code' => $this->item_code,
            'name' => $this->name,
            'pieces_per_box' => (int) $this->pieces_per_box,
            'selling_price_piece' => (string) $this->selling_price_piece,
            'selling_price_box' => (string) $this->selling_price_box,
            'sellable_stock' => (int) $this->sellable_stock,
            'reserved_stock' => (int) $this->reserved_stock,
            'temp_reserved_stock' => $tempHold,
            'available_stock' => $this->availableStock($tempHold),
            'stock_locations' => $this->stockLocationsPayload(),
            'total_quantity_pieces' => (int) $this->sellable_stock,
            'total_available_pieces' => max(0, $this->availableStock($tempHold)),
            'inventory_revision' => (int) ($this->inventory_revision ?? 1),
            'is_active' => (bool) $this->is_active,
        ];
    }

    /**
     * Warehouse-safe inventory summary: qty fisik saja, tanpa harga jual
     * dan tanpa modal. Gudang hanya boleh melihat/mengubah qty.
     *
     * Bila $location gudang luar (admin_gudang), payload juga memuat
     * store_available_pieces: stok TERSEDIA lokasi store (fisik store
     * dikurangi reservasi pesanan confirmed dan hold draft di store),
     * yaitu batas selisih yang boleh dipindahkan ke gudang luar.
     * Dihitung dari entry store payload lokasi yang sama dengan
     * semantik transfer admin_gudang, termasuk untuk barang yang
     * belum ada di gudang luar itu (katalog/picker tambah barang).
     * Hanya angka tersedia store yang dibuka, bukan rincian lokasi
     * lain, harga, atau modal.
     *
     * @return array<string, mixed>
     */
    public function toWarehouseInventoryArray(?StockLocation $location = null): array
    {
        if ($location !== null) {
            // Gudang lama = lokasi store, admin_gudang = gudang luarnya:
            // angka qty yang tampil hanya qty lokasi itu.
            $payload = collect($this->stockLocationsPayload());
            $entry = $payload->firstWhere('id', (int) $location->id);
            $storeEntry = $payload->firstWhere('type', StockLocation::TYPE_STORE);

            return [
                'id' => $this->id,
                'item_code' => $this->item_code,
                'name' => $this->name,
                'pieces_per_box' => (int) $this->pieces_per_box,
                'sellable_stock' => (int) ($entry['quantity_pieces'] ?? 0),
                'quantity_pieces' => (int) ($entry['quantity_pieces'] ?? 0),
                'reserved_stock' => (int) ($entry['reserved_pieces'] ?? 0),
                'temp_reserved_stock' => (int) ($entry['held_pieces'] ?? 0),
                'available_stock' => (int) ($entry['available_pieces'] ?? 0),
                'available_pieces' => (int) ($entry['available_pieces'] ?? 0),
                'store_available_pieces' => (int) ($storeEntry['available_pieces'] ?? 0),
                'unsellable_stock' => (int) $this->unsellable_stock,
                'stock_location' => $location->toApiArray(),
                'stock_locations' => $entry !== null ? [$entry] : [],
                'is_active' => (bool) $this->is_active,
                'version' => (int) $this->version,
                'inventory_revision' => (int) ($this->inventory_revision ?? 1),
                'updated_at' => $this->updated_at?->toIso8601String(),
            ];
        }

        $tempHold = $this->activeTemporaryHeldStock();

        return [
            'id' => $this->id,
            'item_code' => $this->item_code,
            'name' => $this->name,
            'pieces_per_box' => (int) $this->pieces_per_box,
            'sellable_stock' => (int) $this->sellable_stock,
            'reserved_stock' => (int) $this->reserved_stock,
            'temp_reserved_stock' => $tempHold,
            'available_stock' => $this->availableStock($tempHold),
            'unsellable_stock' => (int) $this->unsellable_stock,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'inventory_revision' => (int) ($this->inventory_revision ?? 1),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Admin inventory summary: includes sellable_stock, reserved_stock, temp_reserved_stock, unsellable_stock, and nullable latest_cost_piece.
     *
     * @return array<string, mixed>
     */
    public function toAdminInventoryArray(): array
    {
        $tempHold = $this->activeTemporaryHeldStock();

        return [
            'id' => $this->id,
            'item_code' => $this->item_code,
            'name' => $this->name,
            'pieces_per_box' => (int) $this->pieces_per_box,
            'selling_price_piece' => (string) $this->selling_price_piece,
            'selling_price_box' => (string) $this->selling_price_box,
            'sellable_stock' => (int) $this->sellable_stock,
            'reserved_stock' => (int) $this->reserved_stock,
            'temp_reserved_stock' => $tempHold,
            'available_stock' => $this->availableStock($tempHold),
            'unsellable_stock' => (int) $this->unsellable_stock,
            'return_pending_inspection_stock' => (int) ($this->return_pending_inspection_stock ?? 0),
            'latest_cost_piece' => $this->latest_cost_piece !== null ? (string) $this->latest_cost_piece : null,
            'has_stock_history' => (bool) $this->has_stock_history,
            // Hard delete permanen boleh meski ada stok/riwayat; hanya
            // ditolak bila masih ada pesanan aktif draft/confirmed atau
            // retur menunggu inspeksi (dicek ProductDeleteService).
            'can_delete' => true,
            'delete_block_reason' => null,
            'stock_locations' => $this->stockLocationsPayload(),
            'total_quantity_pieces' => (int) $this->sellable_stock,
            'total_available_pieces' => max(0, $this->availableStock($tempHold)),
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'inventory_revision' => (int) ($this->inventory_revision ?? 1),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
