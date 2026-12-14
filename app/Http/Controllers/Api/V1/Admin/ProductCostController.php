<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\BelowCostEvaluator;
use App\Support\ProductNameMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductCostController extends Controller
{
    public function updateCost(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'latest_cost_piece' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'acknowledge_zero_cost' => ['nullable', 'boolean'],
            'acknowledge_below_cost' => ['nullable', 'boolean'],
        ]);

        $newCost = ProductNameMatcher::formatDecimal($validated['latest_cost_piece']);

        if (BelowCostEvaluator::isZero($newCost) && ! $request->boolean('acknowledge_zero_cost')) {
            return ApiResponse::error(
                'ZERO_COST_CONFIRMATION_REQUIRED',
                'Harga modal nol memerlukan konfirmasi eksplisit.',
                422,
                ['product_ids' => [$id]],
            );
        }

        /** @var User $actor */
        $actor = $request->user();
        $reason = trim($validated['reason']);

        $result = DB::transaction(function () use ($id, $validated, $newCost, $reason, $request, $actor): array {
            $product = Product::query()->lockForUpdate()->findOrFail($id);

            if ((int) $product->version !== (int) $validated['version']) {
                return [
                    'conflict' => true,
                    'product' => $product,
                ];
            }

            $warning = BelowCostEvaluator::evaluateProduct($product, candidateCostPiece: $newCost);
            if ($warning !== null && ! $request->boolean('acknowledge_below_cost')) {
                return [
                    'below_cost' => [$warning],
                ];
            }

            $costBefore = $product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null;
            if ($costBefore !== $newCost) {
                $product->latest_cost_piece = $newCost;
                $product->version = ((int) $product->version) + 1;
                $product->save();

                ProductCostHistory::query()->create([
                    'product_id' => $product->id,
                    'cost_before' => $costBefore,
                    'cost_after' => $newCost,
                    'change_source' => ProductCostHistory::SOURCE_MANUAL_ADJUSTMENT,
                    'reference_type' => null,
                    'reference_id' => null,
                    'reason' => $reason,
                    'actor_id' => $actor->id,
                ]);

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'product',
                    'entity_id' => $product->id,
                    'action' => 'product.cost_updated',
                    'changes' => [
                        'before' => ['latest_cost_piece' => $costBefore],
                        'after' => ['latest_cost_piece' => $newCost],
                        'reason' => $reason,
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return [
                'product' => $product,
            ];
        });

        if (! empty($result['conflict'])) {
            /** @var Product $current */
            $current = $result['product'];

            return ApiResponse::error(
                'VERSION_CONFLICT',
                'Data barang telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.',
                409,
                [
                    'current_version' => (int) $current->version,
                    'current_product' => $current->toAdminInventoryArray(),
                ],
            );
        }

        if (! empty($result['below_cost'])) {
            return ApiResponse::error(
                'BELOW_COST_CONFIRMATION_REQUIRED',
                'Harga jual berada di bawah modal acuan terbaru. Konfirmasi untuk melanjutkan.',
                422,
                ['warnings' => $result['below_cost']],
            );
        }

        /** @var Product $updated */
        $updated = $result['product'];

        return ApiResponse::success([
            'product' => $updated->toAdminInventoryArray(),
        ]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $product = Product::withTrashed()->findOrFail($id);
        $perPage = (int) ($validated['per_page'] ?? 25);

        $paginator = ProductCostHistory::query()
            ->with('actor')
            ->where('product_id', $product->id)
            ->orderByDesc('id')
            ->paginate($perPage);

        return ApiResponse::success([
            'product' => [
                'id' => $product->id,
                'item_code' => $product->item_code,
                'name' => $product->name,
                'latest_cost_piece' => $product->latest_cost_piece !== null ? (string) $product->latest_cost_piece : null,
            ],
            'items' => collect($paginator->items())->map(
                fn (ProductCostHistory $entry): array => $entry->toApiArray()
            )->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
