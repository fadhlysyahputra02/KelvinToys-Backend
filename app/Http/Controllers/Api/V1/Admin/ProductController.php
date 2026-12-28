<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductDeleteService;
use App\Support\ApiResponse;
use App\Support\BelowCostEvaluator;
use App\Support\ProductNameMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function similarCandidates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'exclude_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $candidates = ProductNameMatcher::findCandidates(
            $validated['name'],
            isset($validated['exclude_id']) ? (int) $validated['exclude_id'] : null,
        );

        return ApiResponse::success([
            'candidates' => $candidates,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('item_code') && is_string($request->input('item_code'))) {
            $request->merge([
                'item_code' => Product::normalizeItemCode($request->input('item_code')),
            ]);
        }

        $validated = $request->validate([
            'item_code' => ['required', 'string', 'min:1', 'max:64', Rule::unique('products', 'item_code')->where('store_id', $request->user()->store_id)],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'pieces_per_box' => ['required', 'integer', 'min:1', 'max:1000000'],
            'selling_price_piece' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'selling_price_box' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'is_active' => ['nullable', 'boolean'],
            'acknowledge_similar_name' => ['nullable', 'boolean'],
        ]);

        $candidates = ProductNameMatcher::findCandidates($validated['name']);
        if ($candidates !== [] && ! $request->boolean('acknowledge_similar_name')) {
            return ApiResponse::error(
                'SIMILAR_NAME_CONFIRMATION_REQUIRED',
                'Ditemukan barang dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.',
                422,
                ['candidates' => $candidates],
            );
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $product = DB::transaction(function () use ($validated, $actor, $request): Product {
                $product = Product::query()->create([
                    'item_code' => $validated['item_code'],
                    'name' => trim($validated['name']),
                    'normalized_name' => Product::normalizeName($validated['name']),
                    'pieces_per_box' => (int) $validated['pieces_per_box'],
                    'selling_price_piece' => ProductNameMatcher::formatDecimal($validated['selling_price_piece']),
                    'selling_price_box' => ProductNameMatcher::formatDecimal($validated['selling_price_box']),
                    'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
                    'version' => 1,
                ]);

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'product',
                    'entity_id' => $product->id,
                    'action' => 'product.created',
                    'changes' => [
                        'after' => [
                            'item_code' => $product->item_code,
                            'name' => $product->name,
                            'pieces_per_box' => (int) $product->pieces_per_box,
                            'selling_price_piece' => (string) $product->selling_price_piece,
                            'selling_price_box' => (string) $product->selling_price_box,
                            'is_active' => (bool) $product->is_active,
                            'version' => (int) $product->version,
                        ],
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return $product;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'Data yang dikirim tidak valid.',
                    422,
                    ['item_code' => ['Kode item sudah digunakan.']],
                );
            }

            throw $e;
        }

        return ApiResponse::success([
            'product' => $product->toApiArray(),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($request->has('item_code') && is_string($request->input('item_code'))) {
            $request->merge([
                'item_code' => Product::normalizeItemCode($request->input('item_code')),
            ]);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'item_code' => ['sometimes', 'required', 'string', 'min:1', 'max:64', Rule::unique('products', 'item_code')->where('store_id', $request->user()->store_id)->ignore($id)],
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'pieces_per_box' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'selling_price_piece' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'selling_price_box' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'acknowledge_similar_name' => ['nullable', 'boolean'],
            'acknowledge_below_cost' => ['nullable', 'boolean'],
            'sellable_stock' => ['prohibited'],
            'stock' => ['prohibited'],
            'latest_cost_piece' => ['prohibited'],
            'has_stock_history' => ['prohibited'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $result = DB::transaction(function () use ($id, $validated, $actor, $request): array {
                $product = Product::query()->lockForUpdate()->findOrFail($id);

                if ((int) $product->version !== (int) $validated['version']) {
                    return [
                        'conflict' => true,
                        'product' => $product,
                    ];
                }

                if (array_key_exists('name', $validated)) {
                    $newName = trim($validated['name']);
                    if (Product::normalizeName($newName) !== $product->normalized_name) {
                        $candidates = ProductNameMatcher::findCandidates($newName, $product->id);
                        if ($candidates !== [] && ! $request->boolean('acknowledge_similar_name')) {
                            return [
                                'similar' => $candidates,
                            ];
                        }
                    }
                }

                $before = [];
                $after = [];

                $assign = function (string $field, mixed $newValue) use ($product, &$before, &$after): void {
                    $oldValue = $product->getAttribute($field);
                    if ((string) $oldValue !== (string) $newValue) {
                        $before[$field] = is_bool($oldValue) ? $oldValue : (is_int($oldValue) ? $oldValue : (string) $oldValue);
                        $after[$field] = $newValue;
                        $product->setAttribute($field, $newValue);
                    }
                };

                if (array_key_exists('item_code', $validated)) {
                    $assign('item_code', $validated['item_code']);
                }

                if (array_key_exists('name', $validated)) {
                    $trimmedName = trim($validated['name']);
                    $assign('name', $trimmedName);
                    $product->normalized_name = Product::normalizeName($trimmedName);
                }

                if (array_key_exists('pieces_per_box', $validated)) {
                    $assign('pieces_per_box', (int) $validated['pieces_per_box']);
                }

                if (array_key_exists('selling_price_piece', $validated)) {
                    $assign('selling_price_piece', ProductNameMatcher::formatDecimal($validated['selling_price_piece']));
                }

                if (array_key_exists('selling_price_box', $validated)) {
                    $assign('selling_price_box', ProductNameMatcher::formatDecimal($validated['selling_price_box']));
                }

                if (
                    $product->latest_cost_piece !== null
                    && (
                        array_key_exists('selling_price_piece', $after)
                        || array_key_exists('selling_price_box', $after)
                        || array_key_exists('pieces_per_box', $after)
                    )
                ) {
                    $warning = BelowCostEvaluator::evaluateProduct($product);
                    if ($warning !== null && ! $request->boolean('acknowledge_below_cost')) {
                        return [
                            'below_cost' => [$warning],
                        ];
                    }
                }

                if ($after !== []) {
                    $product->version = ((int) $product->version) + 1;
                    $product->save();

                    AuditLog::query()->create([
                        'actor_id' => $actor->id,
                        'target_type' => 'product',
                        'entity_id' => $product->id,
                        'action' => 'product.updated',
                        'changes' => [
                            'before' => $before,
                            'after' => $after,
                        ],
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                    ]);
                }

                return [
                    'product' => $product,
                ];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'Data yang dikirim tidak valid.',
                    422,
                    ['item_code' => ['Kode item sudah digunakan.']],
                );
            }

            throw $e;
        }

        if (! empty($result['conflict'])) {
            /** @var Product $current */
            $current = $result['product'];

            return ApiResponse::error(
                'VERSION_CONFLICT',
                'Data barang telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.',
                409,
                [
                    'current_version' => (int) $current->version,
                    'current_product' => $current->toApiArray(),
                ],
            );
        }

        if (! empty($result['similar'])) {
            return ApiResponse::error(
                'SIMILAR_NAME_CONFIRMATION_REQUIRED',
                'Ditemukan barang dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.',
                422,
                ['candidates' => $result['similar']],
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
            'product' => $updated->toApiArray(),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'is_active' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $newStatus = (bool) $validated['is_active'];

        $result = DB::transaction(function () use ($id, $validated, $newStatus, $actor, $request): array {
            $product = Product::query()->lockForUpdate()->findOrFail($id);

            if ((int) $product->version !== (int) $validated['version']) {
                return [
                    'conflict' => true,
                    'product' => $product,
                ];
            }

            $beforeStatus = (bool) $product->is_active;
            if ($beforeStatus !== $newStatus) {
                $product->is_active = $newStatus;
                $product->version = ((int) $product->version) + 1;
                $product->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'product',
                    'entity_id' => $product->id,
                    'action' => 'product.status_updated',
                    'changes' => [
                        'before' => ['is_active' => $beforeStatus],
                        'after' => ['is_active' => $newStatus],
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
                    'current_product' => $current->toApiArray(),
                ],
            );
        }

        /** @var Product $updated */
        $updated = $result['product'];

        return ApiResponse::success([
            'product' => $updated->toApiArray(),
        ]);
    }

    public function destroy(Request $request, int $id, ProductDeleteService $deleteService): JsonResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = $deleteService->hardDelete(
            productId: $id,
            expectedVersion: (int) $validated['version'],
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        if (! empty($result['not_found'])) {
            return ApiResponse::error(
                'NOT_FOUND',
                'Resource tidak ditemukan.',
                404,
            );
        }

        if (! empty($result['conflict'])) {
            /** @var Product $current */
            $current = $result['product'];

            return ApiResponse::error(
                'VERSION_CONFLICT',
                'Data barang telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.',
                409,
                [
                    'current_version' => (int) $current->version,
                    'current_product' => $current->toApiArray(),
                ],
            );
        }

        if (! empty($result['blocked'])) {
            return ApiResponse::error(
                'PRODUCT_DELETE_BLOCKED',
                $result['message'] ?? 'Barang tidak bisa dihapus permanen saat ini.',
                422,
                [
                    'reasons' => $result['reasons'] ?? [],
                    'active_order_numbers' => $result['active_order_numbers'] ?? [],
                ],
            );
        }

        return ApiResponse::success([
            'deleted' => true,
            'id' => $result['product_id'],
            'item_code' => $result['item_code'],
            'history_preserved_as_snapshot' => $result['history_preserved_as_snapshot'] ?? null,
        ]);
    }
}
