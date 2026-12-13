<?php

namespace App\Support;

use App\Models\Product;

class ProductNameMatcher
{
    /**
     * Find similar product name candidates using normalized text and indexed DB queries.
     *
     * @return list<array<string, mixed>>
     */
    public static function findCandidates(string $name, ?int $excludeProductId = null, int $limit = 10): array
    {
        $normalized = Product::normalizeName($name);
        if ($normalized === '') {
            return [];
        }

        $escaped = addcslashes($normalized, '%_\\');
        $tokens = array_values(array_filter(
            explode(' ', $normalized),
            static fn (string $token): bool => mb_strlen($token, 'UTF-8') >= 3,
        ));

        $query = Product::query()
            ->select(['id', 'item_code', 'name', 'normalized_name', 'is_active'])
            ->when($excludeProductId !== null, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->where(function ($q) use ($normalized, $escaped, $tokens): void {
                $q->where('normalized_name', '=', $normalized)
                    ->orWhere('normalized_name', 'like', "%{$escaped}%");

                if (count($tokens) >= 2) {
                    $q->orWhere(function ($tokenQuery) use ($tokens): void {
                        foreach (array_slice($tokens, 0, 2) as $token) {
                            $tokenEscaped = addcslashes($token, '%_\\');
                            $tokenQuery->where('normalized_name', 'like', "%{$tokenEscaped}%");
                        }
                    });
                }
            })
            ->orderByRaw('CASE WHEN normalized_name = ? THEN 0 WHEN normalized_name LIKE ? THEN 1 ELSE 2 END', [
                $normalized,
                "{$escaped}%",
            ])
            ->orderBy('name')
            ->limit($limit);

        return $query->get()->map(static fn (Product $product): array => [
            'id' => $product->id,
            'item_code' => $product->item_code,
            'name' => $product->name,
            'is_active' => (bool) $product->is_active,
        ])->all();
    }

    /**
     * Format a validated non-negative decimal input into an exact 2-decimal string without float math.
     */
    public static function formatDecimal(string|int|float $value): string
    {
        $raw = trim((string) $value);
        if (! str_contains($raw, '.')) {
            return $raw.'.00';
        }

        [$whole, $fraction] = explode('.', $raw, 2);
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0', STR_PAD_RIGHT);

        return "{$whole}.{$fraction}";
    }
}
