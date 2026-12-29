<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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
     * Sertakan `last_order_at` hasil subquery agar daftar pelanggan
     * tidak N+1 saat diserialisasi.
     *
     * Semantiknya sama persis dengan auto-nonaktif customer
     * (DeactivateInactiveCustomersCommand): penjualan final terakhir
     * adalah MAX(sales.finalized_at) untuk customer ini DI TOKONYA
     * SENDIRI (store_id sama). Pesanan draft/confirmed/batal tidak
     * punya baris `sales`, jadi tidak terhitung; penjualan yang
     * tercatat di toko lain juga tidak terhitung.
     *
     * @param  Builder<Customer>  $query
     * @return Builder<Customer>
     */
    public function scopeWithLastOrderAt(Builder $query): Builder
    {
        return $query
            ->select('customers.*')
            ->selectSub(
                DB::table('sales')
                    ->selectRaw('MAX(finalized_at)')
                    ->whereColumn('sales.customer_id', 'customers.id')
                    ->whereColumn('sales.store_id', 'customers.store_id'),
                'last_order_at'
            );
    }

    /**
     * Instant penjualan final terakhir customer ini di tokonya sendiri,
     * atau null bila belum pernah order final. Nilai tersimpan UTC
     * (sesi database dipin +00:00), jadi di-parse sebagai zona aplikasi.
     */
    public function lastOrderAt(): ?CarbonImmutable
    {
        if (array_key_exists('last_order_at', $this->attributes)) {
            $value = $this->attributes['last_order_at'];
        } elseif ($this->exists && $this->id !== null) {
            $value = DB::table('sales')
                ->where('store_id', $this->store_id)
                ->where('customer_id', $this->id)
                ->max('finalized_at');
        } else {
            $value = null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        return CarbonImmutable::parse((string) $value, (string) config('app.timezone', 'UTC'));
    }

    /**
     * Explicit public-safe serializer. Never exposes normalized_name or
     * transaction history details.
     *
     * Kontrak order terakhir untuk frontend:
     * - `last_order_at`: ISO-8601 zona bisnis Asia/Jakarta (offset
     *   +07:00), mis. `2026-12-20T09:30:00+07:00`; null bila customer
     *   belum pernah punya penjualan final di tokonya.
     * - `days_since_last_order`: selisih HARI KALENDER Asia/Jakarta
     *   dari tanggal order terakhir ke hari ini (order hari ini = 0,
     *   kemarin = 1, berapa pun jamnya); null bila belum pernah order.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $businessTimezone = (string) config('reports.business_timezone', 'Asia/Jakarta');
        $lastOrderAt = $this->lastOrderAt()?->setTimezone($businessTimezone);

        $daysSinceLastOrder = null;
        if ($lastOrderAt !== null) {
            $daysSinceLastOrder = max(0, (int) $lastOrderAt->startOfDay()
                ->diffInDays(CarbonImmutable::now($businessTimezone)->startOfDay()));
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'last_order_at' => $lastOrderAt?->toIso8601String(),
            'days_since_last_order' => $daysSinceLastOrder,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
