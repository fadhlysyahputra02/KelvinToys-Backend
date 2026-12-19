<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:64'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $perPage = (int) ($validated['per_page'] ?? 15);
        $query = User::query()
            ->where('store_id', $actor->store_id)
            ->where('role', User::ROLE_SALES)
            ->orderByDesc('id');

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        if (array_key_exists('is_active', $validated)) {
            $query->where('is_active', (bool) $validated['is_active']);
        }

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'items' => collect($paginator->items())->map(fn (User $user): array => $user->toApiArray())->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'alpha_dash', 'min:3', 'max:64', Rule::unique('users', 'username')],
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $sales = DB::transaction(function () use ($validated, $actor, $request): User {
            $user = new User;
            $user->store_id = $actor->store_id;
            $user->name = $validated['name'];
            $user->username = $validated['username'];
            $user->password = $validated['password'];
            $user->role = User::ROLE_SALES;
            $user->is_active = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;
            $user->auth_version = 1;
            $user->save();

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'sales.created',
                'changes' => [
                    'after' => [
                        'name' => $user->name,
                        'username' => $user->username,
                        'role' => $user->role,
                        'is_active' => $user->is_active,
                    ],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $user;
        });

        return ApiResponse::success([
            'user' => $sales->toApiArray(),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $sales = DB::transaction(function () use ($id, $validated, $actor, $request): User {
            $user = User::query()
                ->where('store_id', $actor->store_id)
                ->where('role', User::ROLE_SALES)
                ->lockForUpdate()
                ->findOrFail($id);

            $beforeName = $user->name;
            $user->name = $validated['name'];
            $user->save();

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'sales.updated',
                'changes' => [
                    'before' => ['name' => $beforeName],
                    'after' => ['name' => $user->name],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $user;
        });

        return ApiResponse::success([
            'user' => $sales->toApiArray(),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $newStatus = (bool) $validated['is_active'];

        $sales = DB::transaction(function () use ($id, $newStatus, $actor, $request): User {
            $user = User::query()
                ->where('store_id', $actor->store_id)
                ->where('role', User::ROLE_SALES)
                ->lockForUpdate()
                ->findOrFail($id);

            $beforeStatus = (bool) $user->is_active;
            $user->is_active = $newStatus;

            if (! $newStatus) {
                $user->auth_version = ((int) $user->auth_version) + 1;
            }

            $user->save();

            if (! $newStatus) {
                $user->tokens()->delete();
            }

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'sales.status_updated',
                'changes' => [
                    'before' => ['is_active' => $beforeStatus],
                    'after' => ['is_active' => $user->is_active],
                    'sessions_revoked' => ! $newStatus,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $user;
        });

        return ApiResponse::success([
            'user' => $sales->toApiArray(),
        ]);
    }

    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($id, $validated, $actor, $request): void {
            $user = User::query()
                ->where('store_id', $actor->store_id)
                ->where('role', User::ROLE_SALES)
                ->lockForUpdate()
                ->findOrFail($id);

            $user->password = $validated['password'];
            $user->auth_version = ((int) $user->auth_version) + 1;
            $user->save();

            $user->tokens()->delete();

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'sales.password_reset',
                'changes' => [
                    'sessions_revoked' => true,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return ApiResponse::success([
            'message' => 'Password akun sales berhasil direset dan seluruh sesi aktif telah dicabut.',
        ]);
    }
}
