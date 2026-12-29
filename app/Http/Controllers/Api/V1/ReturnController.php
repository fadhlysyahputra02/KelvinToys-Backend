<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SalesReturn;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sale_id' => ['nullable', 'integer', 'min:1'],
            'inspection_status' => ['nullable', 'string', Rule::in([
                SalesReturn::INSPECTION_PENDING,
                SalesReturn::INSPECTION_PARTIAL,
                SalesReturn::INSPECTION_COMPLETED,
            ])],
            'refund_status' => ['nullable', 'string', Rule::in([
                SalesReturn::REFUND_NOT_REQUIRED,
                SalesReturn::REFUND_PENDING,
                SalesReturn::REFUND_SETTLED,
            ])],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $includeCost = $user->isAdministrator();
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = SalesReturn::query()
            ->with(['sale', 'salesOwner', 'creator'])
            ->orderByDesc('posted_at')
            ->orderByDesc('id');

        if ($user->isSales()) {
            $query->where('sales_owner_id', $user->id);
        }

        if (! empty($validated['sale_id'])) {
            $query->where('sale_id', (int) $validated['sale_id']);
        }

        if (! empty($validated['inspection_status'])) {
            $query->where('inspection_status', $validated['inspection_status']);
        }

        if (! empty($validated['refund_status'])) {
            $query->where('refund_status', $validated['refund_status']);
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped): void {
                $q->where('return_number', 'like', "%{$escaped}%")
                    ->orWhere('customer_name_snapshot', 'like', "%{$escaped}%")
                    ->orWhereHas('sale', function ($sq) use ($escaped): void {
                        $sq->where('sale_number', 'like', "%{$escaped}%");
                    });
            });
        }

        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'posted_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(
                fn (SalesReturn $ret): array => $ret->toApiArray(includeCost: $includeCost, includeDetails: false)
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $includeCost = $user->isAdministrator();

        $salesReturn = SalesReturn::query()
            ->with(['sale', 'salesOwner', 'creator', 'items', 'refund.recorder', 'inspections.items', 'inspections.inspector'])
            ->find($id);

        if ($salesReturn === null) {
            return ApiResponse::error('RETURN_NOT_FOUND', 'Dokumen retur tidak ditemukan.', 404);
        }

        if ($user->isSales() && (int) $salesReturn->sales_owner_id !== (int) $user->id) {
            return ApiResponse::error('FORBIDDEN', 'Anda tidak memiliki akses ke dokumen retur milik sales lain.', 403);
        }

        return ApiResponse::success([
            'sales_return' => $salesReturn->toApiArray(includeCost: $includeCost, includeDetails: true),
        ]);
    }
}
