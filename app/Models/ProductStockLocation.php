<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stok satu barang di satu lokasi. quantity_pieces adalah stok fisik
 * layak jual di lokasi itu (termasuk yang ter-reservasi),
 * reserved_pieces bagian yang sudah dibooking pesanan confirmed.
 * Total semua lokasi = products.sellable_stock / reserved_stock.
 */
class ProductStockLocation extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_id',
        'product_id',
        'stock_location_id',
        'quantity_pieces',
        'reserved_pieces',
        'transfer_reserved_pieces',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'product_id' => 'integer',
            'stock_location_id' => 'integer',
            'quantity_pieces' => 'integer',
            'reserved_pieces' => 'integer',
            'transfer_reserved_pieces' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function stockLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }
}
