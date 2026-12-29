<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'created_at',
        'updated_at',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'sort_by' => ['nullable', 'string', Rule::in(self::SORTABLE_COLUMNS)],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 25);
        $sortBy = $validated['sort_by'] ?? 'name';
        $sortDir = $validated['sort_dir'] ?? 'asc';
        $search = Customer::normalizeDisplayName((string) ($validated['search'] ?? ''));

        // withLastOrderAt: last_order_at/days_since_last_order ikut
        // payload tiap item tanpa query tambahan per pelanggan.
        $query = Customer::query()->withLastOrderAt();

        if ($user->isSales()) {
            $query->where('is_active', true);
        } elseif (array_key_exists('is_active', $validated)) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where('name', 'like', "%{$escaped}%");
        }

        $query->orderBy($sortBy, $sortDir)->orderBy('id', 'asc');

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(fn (Customer $customer): array => $customer->toApiArray())->all(),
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

        $query = Customer::query()->withLastOrderAt();
        if ($user->isSales()) {
            $query->where('is_active', true);
        }

        $customer = $query->findOrFail($id);

        return ApiResponse::success([
            'customer' => $customer->toApiArray(),
        ]);
    }
}
