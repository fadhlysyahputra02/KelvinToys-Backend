<?php

namespace App\Models\Concerns;

use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Isolasi multi-toko: setiap model data terikat ke satu toko (store_id).
 *
 * - Query otomatis dibatasi ke toko pengguna yang sedang login, sehingga
 *   data toko lain tidak terlihat (termasuk saat menebak ID: hasilnya 404).
 * - Saat membuat data, store_id diisi otomatis dari pengguna yang login.
 * - Tanpa pengguna login (console/job), scope tidak diterapkan agar perintah
 *   pemeliharaan tetap bisa bekerja lintas toko; pembuatan data dari console
 *   memakai toko pertama bila store_id tidak diberikan eksplisit.
 */
trait BelongsToStore
{
    protected static function bootBelongsToStore(): void
    {
        static::addGlobalScope('store', function (Builder $query): void {
            $storeId = static::currentStoreId();

            if ($storeId !== null) {
                $query->where($query->getModel()->getTable().'.store_id', $storeId);
            }
        });

        static::creating(function ($model): void {
            if (! empty($model->store_id)) {
                return;
            }

            $model->store_id = static::currentStoreId()
                ?? static::storeIdFromParent($model)
                ?? static::fallbackStoreId();
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public static function currentStoreId(): ?int
    {
        // Hanya pakai pengguna yang sudah ter-resolve middleware auth.
        // Memanggil resolver di luar request (mis. query console di antara
        // dua request) bisa meng-cache pengguna lama di guard.
        $user = null;
        foreach (['sanctum', 'web'] as $guard) {
            $instance = Auth::guard($guard);
            if ($instance->hasUser()) {
                $user = $instance->user();
                break;
            }
        }

        if ($user instanceof User && $user->store_id !== null) {
            return (int) $user->store_id;
        }

        return null;
    }

    /**
     * Tabel rincian mengikuti toko induknya bila induknya diketahui.
     */
    protected static function storeIdFromParent($model): ?int
    {
        $parents = [
            'order_id' => 'orders',
            'sale_id' => 'sales',
            'sales_return_id' => 'sales_returns',
            'sales_return_inspection_id' => 'sales_return_inspections',
            'stock_receipt_id' => 'stock_receipts',
            'product_id' => 'products',
            'actor_id' => 'users',
            'owner_id' => 'users',
            'sales_owner_id' => 'users',
            'created_by' => 'users',
        ];

        foreach ($parents as $column => $table) {
            $parentId = $model->{$column} ?? null;

            if ($parentId !== null && Schema::hasTable($table)) {
                $storeId = DB::table($table)
                    ->where('id', $parentId)
                    ->value('store_id');

                if ($storeId !== null) {
                    return (int) $storeId;
                }
            }
        }

        return null;
    }

    protected static function fallbackStoreId(): ?int
    {
        if (! app()->runningInConsole()) {
            return null;
        }

        return Store::query()->orderBy('id')->value('id');
    }
}
