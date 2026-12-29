<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\BusinessDateFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'payment_method' => ['nullable', 'string', Rule::in([Sale::METHOD_CASH, Sale::METHOD_TRANSFER, Sale::METHOD_MIXED])],
            'sales_owner_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $includeCost = $user->isAdministrator();
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = Sale::query()
            ->with(['salesOwner', 'finalizer'])
            ->orderByDesc('finalized_at')
            ->orderByDesc('id');

        if ($user->isSales()) {
            $query->where('sales_owner_id', $user->id);
        } elseif (! empty($validated['sales_owner_id'])) {
            $query->where('sales_owner_id', (int) $validated['sales_owner_id']);
        }

        if (! empty($validated['payment_method'])) {
            $query->where('payment_method', $validated['payment_method']);
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped): void {
                $q->where('sale_number', 'like', "%{$escaped}%")
                    ->orWhere('customer_name_snapshot', 'like', "%{$escaped}%");
            });
        }

        // Tanggal bisnis Asia/Jakarta -> rentang UTC, bukan whereDate()
        // yang bergantung zona sesi database (lihat BusinessDateFilter).
        BusinessDateFilter::apply($query, 'finalized_at', $validated['date_from'] ?? null, $validated['date_to'] ?? null);

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(
                fn (Sale $sale): array => $sale->toApiArray(includeCost: $includeCost)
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

        $sale = Sale::query()->with(['salesOwner', 'finalizer', 'items'])->findOrFail($id);

        if ($user->isSales() && (int) $sale->sales_owner_id !== (int) $user->id) {
            return ApiResponse::error(
                'FORBIDDEN',
                'Anda tidak memiliki hak akses untuk melihat penjualan sales lain.',
                403,
            );
        }

        return ApiResponse::success([
            'sale' => $sale->toApiArray(includeCost: $user->isAdministrator(), includeItems: true),
        ]);
    }
}
