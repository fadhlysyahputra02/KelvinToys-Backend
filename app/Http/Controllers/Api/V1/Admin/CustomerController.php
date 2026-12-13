<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\CustomerNameMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function similarCandidates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'exclude_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $candidates = CustomerNameMatcher::findCandidates(
            $validated['name'],
            isset($validated['exclude_id']) ? (int) $validated['exclude_id'] : null,
        );

        return ApiResponse::success([
            'candidates' => $candidates,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('name') && is_string($request->input('name'))) {
            $request->merge([
                'name' => Customer::normalizeDisplayName($request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'acknowledge_similar_name' => ['nullable', 'boolean'],
        ]);

        $candidates = CustomerNameMatcher::findCandidates($validated['name']);
        if ($candidates !== [] && ! $request->boolean('acknowledge_similar_name')) {
            return ApiResponse::error(
                'SIMILAR_NAME_CONFIRMATION_REQUIRED',
                'Ditemukan customer dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.',
                422,
                ['candidates' => $candidates],
            );
        }

        /** @var User $actor */
        $actor = $request->user();

        $customer = DB::transaction(function () use ($validated, $actor, $request): Customer {
            $customer = Customer::query()->create([
                'name' => $validated['name'],
                'normalized_name' => Customer::normalizeSearchName($validated['name']),
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
                'version' => 1,
            ]);

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_type' => 'customer',
                'entity_id' => $customer->id,
                'action' => 'customer.created',
                'changes' => [
                    'after' => [
                        'name' => $customer->name,
                        'is_active' => (bool) $customer->is_active,
                        'version' => (int) $customer->version,
                    ],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $customer;
        });

        return ApiResponse::success([
            'customer' => $customer->toApiArray(),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($request->has('name') && is_string($request->input('name'))) {
            $request->merge([
                'name' => Customer::normalizeDisplayName($request->input('name')),
            ]);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'acknowledge_similar_name' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $validated, $actor, $request): array {
            $customer = Customer::query()->lockForUpdate()->findOrFail($id);

            if ((int) $customer->version !== (int) $validated['version']) {
                return [
                    'conflict' => true,
                    'customer' => $customer,
                ];
            }

            $newName = $validated['name'];
            $newNormalized = Customer::normalizeSearchName($newName);

            if ($newNormalized !== $customer->normalized_name) {
                $candidates = CustomerNameMatcher::findCandidates($newName, $customer->id);
                if ($candidates !== [] && ! $request->boolean('acknowledge_similar_name')) {
                    return [
                        'similar' => $candidates,
                    ];
                }
            }

            if ($customer->name !== $newName) {
                $beforeName = $customer->name;
                $customer->name = $newName;
                $customer->normalized_name = $newNormalized;
                $customer->version = ((int) $customer->version) + 1;
                $customer->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'customer',
                    'entity_id' => $customer->id,
                    'action' => 'customer.updated',
                    'changes' => [
                        'before' => ['name' => $beforeName],
                        'after' => ['name' => $customer->name],
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return [
                'customer' => $customer,
            ];
        });

        if (! empty($result['conflict'])) {
            /** @var Customer $current */
            $current = $result['customer'];

            return ApiResponse::error(
                'VERSION_CONFLICT',
                'Data customer telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.',
                409,
                [
                    'current_version' => (int) $current->version,
                    'current_customer' => $current->toApiArray(),
                ],
            );
        }

        if (! empty($result['similar'])) {
            return ApiResponse::error(
                'SIMILAR_NAME_CONFIRMATION_REQUIRED',
                'Ditemukan customer dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.',
                422,
                ['candidates' => $result['similar']],
            );
        }

        /** @var Customer $updated */
        $updated = $result['customer'];

        return ApiResponse::success([
            'customer' => $updated->toApiArray(),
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
            $customer = Customer::query()->lockForUpdate()->findOrFail($id);

            if ((int) $customer->version !== (int) $validated['version']) {
                return [
                    'conflict' => true,
                    'customer' => $customer,
                ];
            }

            $beforeStatus = (bool) $customer->is_active;
            if ($beforeStatus !== $newStatus) {
                $customer->is_active = $newStatus;
                $customer->version = ((int) $customer->version) + 1;
                $customer->save();

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_type' => 'customer',
                    'entity_id' => $customer->id,
                    'action' => 'customer.status_updated',
                    'changes' => [
                        'before' => ['is_active' => $beforeStatus],
                        'after' => ['is_active' => $newStatus],
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return [
                'customer' => $customer,
            ];
        });

        if (! empty($result['conflict'])) {
            /** @var Customer $current */
            $current = $result['customer'];

            return ApiResponse::error(
                'VERSION_CONFLICT',
                'Data customer telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.',
                409,
                [
                    'current_version' => (int) $current->version,
                    'current_customer' => $current->toApiArray(),
                ],
            );
        }

        /** @var Customer $updated */
        $updated = $result['customer'];

        return ApiResponse::success([
            'customer' => $updated->toApiArray(),
        ]);
    }
}
