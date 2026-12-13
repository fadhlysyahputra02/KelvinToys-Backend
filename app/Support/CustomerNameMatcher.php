<?php

namespace App\Support;

use App\Models\Customer;

class CustomerNameMatcher
{
    /**
     * Find similar customer name candidates in the database (bounded, no full-table load).
     *
     * @return list<array<string, mixed>>
     */
    public static function findCandidates(string $name, ?int $excludeCustomerId = null, int $limit = 10): array
    {
        $normalized = Customer::normalizeSearchName($name);
        if ($normalized === '') {
            return [];
        }

        $escaped = addcslashes($normalized, '%_\\');
        $tokens = array_values(array_filter(
            explode(' ', $normalized),
            static fn (string $token): bool => mb_strlen($token, 'UTF-8') >= 3,
        ));

        $query = Customer::query()
            ->select(['id', 'name', 'normalized_name', 'is_active'])
            ->when($excludeCustomerId !== null, fn ($q) => $q->where('id', '!=', $excludeCustomerId))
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
            ->orderBy('id')
            ->limit($limit);

        return $query->get()->map(static fn (Customer $customer): array => [
            'id' => $customer->id,
            'name' => $customer->name,
            'is_active' => (bool) $customer->is_active,
        ])->all();
    }
}
