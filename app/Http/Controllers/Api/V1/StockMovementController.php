<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Riwayat pergerakan stok (log mutasi): transfer, pengurangan
 * checklist, edit qty, tambah/hapus stok, cancel/release reservasi,
 * retur. Setiap baris mencatat siapa, kapan, dari/ke lokasi, qty
 * fisik lokasi sebelum/sesudah, saldo reservasi sebelum/sesudah, dan
 * referensi order/checklist/transfer/operasi.
 *
 * Admin utama melihat semua lokasi store-nya dan bisa filter
 * lokasi/item/tipe/tanggal. Admin_gudang hanya riwayat gudang
 * luarnya (filter lokasi lain diabaikan/dipaksa ke gudangnya);
 * belum terikat ditolak 403.
 */
class StockMovementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
            'movement_type' => ['nullable', 'string', 'max:32'],
            'stock_bucket' => ['nullable', 'string', Rule::in([
                StockMovement::BUCKET_SELLABLE,
                StockMovement::BUCKET_UNSELLABLE,
                StockMovement::BUCKET_RETURN_PENDING_INSPECTION,
            ])],
            'reference_type' => ['nullable', 'string', 'max:64'],
            'reference_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $forcedLocationId = null;
        if (! $actor->isAdministrator()) {
            if (! $actor->isAdminGudang() || $actor->stock_location_id === null) {
                return ApiResponse::error(
                    'ADMIN_GUDANG_LOCATION_REQUIRED',
                    'Akun admin gudang belum terikat gudang luar. Hubungi admin utama toko untuk penugasan.',
                    403,
                );
            }
            $forcedLocationId = (int) $actor->stock_location_id;
        }

        $perPage = (int) ($validated['per_page'] ?? 25);
        $locationId = $forcedLocationId
            ?? (isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null);

        $query = StockMovement::query()
            ->with(['product', 'actor', 'stockLocation', 'fromStockLocation', 'toStockLocation'])
            ->orderByDesc('id');

        if ($locationId !== null) {
            // Baris menyentuh lokasi ini sebagai lokasi utama, asal,
            // atau tujuan (transfer muncul di kedua sisi).
            $query->where(function ($q) use ($locationId): void {
                $q->where('stock_location_id', $locationId)
                    ->orWhere('from_stock_location_id', $locationId)
                    ->orWhere('to_stock_location_id', $locationId);
            });
        }
        if (! empty($validated['product_id'])) {
            $query->where('product_id', (int) $validated['product_id']);
        }
        if (! empty($validated['movement_type'])) {
            $query->where('movement_type', $validated['movement_type']);
        }
        if (! empty($validated['stock_bucket'])) {
            $query->where('stock_bucket', $validated['stock_bucket']);
        }
        if (! empty($validated['reference_type'])) {
            $query->where('reference_type', $validated['reference_type']);
        }
        if (! empty($validated['reference_id'])) {
            $query->where('reference_id', (int) $validated['reference_id']);
        }
        if (! empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())
                ->map(fn (StockMovement $movement): array => $movement->toApiArray())
                ->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
