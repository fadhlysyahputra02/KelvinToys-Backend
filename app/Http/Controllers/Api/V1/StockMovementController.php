<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockMovementHistoryService;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 *
 * Respons berupa daftar EVENT: pasangan transfer_out/transfer_in
 * digabung satu event type=transfer berlabel "Transfer stok"
 * (quantity, from_location, to_location, saldo kedua lokasi, total
 * tetap, aktor, occurred_at, referensi transfer). Filter lokasi
 * asal maupun tujuan menampilkan event gabungan yang sama satu
 * kali; tanpa filter juga satu kali. Filter movement_type
 * transfer/transfer_out/transfer_in ketiganya memilih event
 * transfer gabungan itu. Tipe lain satu baris = satu event dengan
 * label Bahasa Indonesia (lihat StockMovement::TYPE_LABELS).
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

        // Satu transfer = satu event: baris transfer_in yang punya
        // pasangan transfer_out tidak dihitung/ditampilkan sendiri
        // (saldo sisi tujuannya dilengkapi presenter dari pasangan
        // itu). Transfer_in yatim (data lama tanpa pasangan) tetap
        // tampil sebagai event transfer satu sisi.
        $query->whereNot(function ($q): void {
            $q->where('stock_movements.movement_type', StockMovement::TYPE_TRANSFER_IN)
                ->whereExists(function (QueryBuilder $sub): void {
                    $sub->selectRaw('1')
                        ->from('stock_movements as transfer_pair')
                        ->where('transfer_pair.movement_type', StockMovement::TYPE_TRANSFER_OUT)
                        ->whereColumn('transfer_pair.store_id', 'stock_movements.store_id')
                        ->where(function (QueryBuilder $match): void {
                            $match->where(function (QueryBuilder $byPair): void {
                                $byPair->whereNotNull('stock_movements.pair_group_id')
                                    ->whereColumn('transfer_pair.pair_group_id', 'stock_movements.pair_group_id');
                            })->orWhere(function (QueryBuilder $byReference): void {
                                $byReference->where('stock_movements.reference_type', 'stock_transfer')
                                    ->whereColumn('transfer_pair.reference_type', 'stock_movements.reference_type')
                                    ->whereColumn('transfer_pair.reference_id', 'stock_movements.reference_id')
                                    ->whereColumn('transfer_pair.product_id', 'stock_movements.product_id');
                            });
                        });
                });
        });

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
            if (in_array($validated['movement_type'], [
                StockMovement::TYPE_TRANSFER,
                StockMovement::TYPE_TRANSFER_OUT,
                StockMovement::TYPE_TRANSFER_IN,
            ], true)) {
                $query->whereIn('movement_type', [
                    StockMovement::TYPE_TRANSFER_OUT,
                    StockMovement::TYPE_TRANSFER_IN,
                ]);
            } else {
                $query->where('movement_type', $validated['movement_type']);
            }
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
        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'created_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => app(StockMovementHistoryService::class)
                ->present(collect($paginator->items()), $locationId),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
