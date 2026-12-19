<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use BelongsToStore;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id',
        'name',
        'normalized_name',
        'is_active',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }

    public static function normalizeDisplayName(string $name): string
    {
        return trim((string) (preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name)));
    }

    public static function normalizeSearchName(string $name): string
    {
        $lower = mb_strtolower(trim($name), 'UTF-8');
        $cleaned = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower) ?? $lower;

        return trim((string) (preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned));
    }

    /**
     * Explicit public-safe serializer. Never exposes normalized_name or transaction history.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
