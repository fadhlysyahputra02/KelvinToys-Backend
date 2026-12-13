<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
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
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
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
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
