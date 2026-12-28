<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Services\SalesLoginLockService;
use App\Support\ApiResponse;
use App\Support\UserAccountHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Pengelolaan akun gudang oleh administrator toko yang sama, mengikuti
 * pola akun sales: buat, ubah nama, aktif/nonaktif, reset password,
 * hapus. Menonaktifkan/reset/hapus mencabut seluruh sesi sehingga
 * kunci login satu perangkat gudang lepas.
 *
 * Hapus: akun tanpa riwayat dihapus permanen; akun yang sudah pernah
 * mencentang/menyelesaikan checklist, menyesuaikan stok, atau menjadi
 * aktor audit hanya dinonaktifkan agar atribusi riwayat tetap utuh.
 *
 * Jalur lama ini tetap backward-compatible dan kini juga mengenali
 * akun multi-akses yang memegang akses gudang (warehouse dan/atau
 * admin_gudang). Mengubah role gudang di sini mengganti akses gudang
 * akun itu tetapi mempertahankan akses sales-nya; mengubah daftar
 * akses lengkap lewat endpoint karyawan (admin/employees).
 */
class WarehouseUserController extends Controller
{
    public function __construct(
        private readonly AppNotificationService $notifications,
        private readonly SalesLoginLockService $loginLock,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:64'],
            'is_active' => ['nullable', 'boolean'],
            'role' => ['nullable', 'string', Rule::in([User::ROLE_WAREHOUSE, User::ROLE_ADMIN_GUDANG])],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $query = User::query()
            ->with('accessRecords')
            ->where('store_id', $actor->store_id)
            ->withAccess([User::ROLE_WAREHOUSE, User::ROLE_ADMIN_GUDANG])
            ->when(! empty($validated['role']), fn ($q) => $q->withAccess($validated['role']))
            ->when(! empty($validated['stock_location_id']), fn ($q) => $q->where('stock_location_id', (int) $validated['stock_location_id']))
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
            // Hanya admin_gudang yang diakui sebagai role khusus;
            // nilai lain (termasuk administrator) tetap gudang biasa
            // agar endpoint ini tidak bisa membuat akun admin.
            'role' => ['nullable', 'string', 'max:32'],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $role = ($validated['role'] ?? null) === User::ROLE_ADMIN_GUDANG
            ? User::ROLE_ADMIN_GUDANG
            : User::ROLE_WAREHOUSE;

        $locationError = $this->validateLocationBinding($actor, $role === User::ROLE_ADMIN_GUDANG, isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null);
        if ($locationError !== null) {
            return $locationError;
        }

        $warehouse = DB::transaction(function () use ($validated, $actor, $request, $role): User {
            $user = new User;
            $user->store_id = $actor->store_id;
            $user->stock_location_id = $role === User::ROLE_ADMIN_GUDANG
                ? (int) $validated['stock_location_id']
                : null;
            $user->name = $validated['name'];
            $user->username = $validated['username'];
            $user->password = $validated['password'];
            $user->role = $role;
            $user->is_active = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;
            $user->auth_version = 1;
            $user->save();
            $user->syncAccesses([$role], $user->stock_location_id !== null ? (int) $user->stock_location_id : null);

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'warehouse.created',
                'changes' => [
                    'after' => [
                        'name' => $user->name,
                        'username' => $user->username,
                        'role' => $user->role,
                        'accesses' => $user->accessList(),
                        'stock_location_id' => $user->stock_location_id,
                        'is_active' => $user->is_active,
                    ],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $this->notifications->notifyAdmins(
                storeId: (int) $actor->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_account.created',
                title: 'Akun gudang baru dibuat',
                body: "Akun gudang {$user->name} ({$user->username}) dibuat oleh {$actor->name}.",
                targetType: 'user',
                targetId: (int) $user->id,
                targetPath: '/admin/pengguna-gudang',
                dedupeKey: "warehouse_account:{$user->id}:created",
            );

            return $user;
        });

        return ApiResponse::success([
            'user' => $warehouse->toApiArray(),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', Rule::in([User::ROLE_WAREHOUSE, User::ROLE_ADMIN_GUDANG])],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $existing = User::query()
            ->where('store_id', $actor->store_id)
            ->withAccess([User::ROLE_WAREHOUSE, User::ROLE_ADMIN_GUDANG])
            ->findOrFail($id);

        // Role gudang eksplisit mengganti akses gudang akun ini
        // (warehouse <-> admin_gudang) tetapi mempertahankan akses
        // sales multi-aksesnya. Tanpa role, akses dibiarkan apa
        // adanya (termasuk akun warehouse+admin_gudang sekaligus).
        $currentAccesses = $existing->accessList();
        if (! empty($validated['role'])) {
            $finalAccesses = User::normalizeAccesses([
                ...array_filter($currentAccesses, fn (string $access): bool => $access === User::ROLE_SALES),
                $validated['role'],
            ]);
        } else {
            $finalAccesses = $currentAccesses;
        }

        $requestedLocationId = array_key_exists('stock_location_id', $validated)
            ? $validated['stock_location_id']
            : $existing->stock_location_id;
        $finalLocationId = in_array(User::ROLE_ADMIN_GUDANG, $finalAccesses, true)
            ? ($requestedLocationId !== null ? (int) $requestedLocationId : null)
            : null;

        $locationError = $this->validateLocationBinding(
            $actor,
            in_array(User::ROLE_ADMIN_GUDANG, $finalAccesses, true),
            $finalLocationId,
        );
        if ($locationError !== null) {
            return $locationError;
        }

        $warehouse = DB::transaction(function () use ($id, $validated, $actor, $request, $finalAccesses, $finalLocationId): User {
            $user = $this->findWarehouseUser($actor, $id);

            $beforeName = $user->name;
            $beforeAccesses = $user->accessList();
            $bindingChanged = $beforeAccesses !== $finalAccesses
                || (int) ($user->stock_location_id ?? 0) !== (int) ($finalLocationId ?? 0);
            if (! empty($validated['name'])) {
                $user->name = $validated['name'];
            }
            if ($bindingChanged) {
                // Ikatan gudang berubah: sesi lama tidak boleh lanjut
                // mengakses gudang sebelumnya (perilaku jalur lama).
                $user->auth_version = ((int) $user->auth_version) + 1;
            }
            $user->syncAccesses($finalAccesses, $finalLocationId);

            if ($bindingChanged) {
                $this->loginLock->revokeAllSessions($user);
            }

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'warehouse.updated',
                'changes' => [
                    'before' => [
                        'name' => $beforeName,
                        'accesses' => $beforeAccesses,
                    ],
                    'after' => [
                        'name' => $user->name,
                        'role' => $user->role,
                        'accesses' => $user->accessList(),
                        'stock_location_id' => $user->stock_location_id,
                    ],
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $user;
        });

        return ApiResponse::success([
            'user' => $warehouse->toApiArray(),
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

        $existing = User::query()
            ->where('store_id', $actor->store_id)
            ->withAccess([User::ROLE_WAREHOUSE, User::ROLE_ADMIN_GUDANG])
            ->findOrFail($id);
        if ($newStatus && $existing->isAdminGudang()) {
            $locationError = $this->validateLocationBinding(
                $actor,
                true,
                $existing->stock_location_id !== null ? (int) $existing->stock_location_id : null,
            );
            if ($locationError !== null) {
                return $locationError;
            }
        }

        $warehouse = DB::transaction(function () use ($id, $newStatus, $actor, $request): User {
            $user = $this->findWarehouseUser($actor, $id);

            $beforeStatus = (bool) $user->is_active;
            $user->is_active = $newStatus;

            if (! $newStatus) {
                $user->auth_version = ((int) $user->auth_version) + 1;
            }

            $user->save();

            if (! $newStatus) {
                $this->loginLock->revokeAllSessions($user);
            }

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'warehouse.status_updated',
                'changes' => [
                    'before' => ['is_active' => $beforeStatus],
                    'after' => ['is_active' => $user->is_active],
                    'sessions_revoked' => ! $newStatus,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            if ($beforeStatus && ! $newStatus) {
                $this->notifications->notifyAdmins(
                    storeId: (int) $actor->store_id,
                    exceptUserId: (int) $actor->id,
                    type: 'warehouse_account.deactivated',
                    title: 'Akun gudang dinonaktifkan',
                    body: "Akun gudang {$user->name} ({$user->username}) dinonaktifkan oleh {$actor->name}.",
                    targetType: 'user',
                    targetId: (int) $user->id,
                    targetPath: '/admin/pengguna-gudang',
                    dedupeKey: "warehouse_account:{$user->id}:deactivated:v{$user->auth_version}",
                );
            }

            return $user;
        });

        return ApiResponse::success([
            'user' => $warehouse->toApiArray(),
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
            $user = $this->findWarehouseUser($actor, $id);

            $user->password = $validated['password'];
            $user->auth_version = ((int) $user->auth_version) + 1;
            $user->save();

            $this->loginLock->revokeAllSessions($user);

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'warehouse.password_reset',
                'changes' => [
                    'sessions_revoked' => true,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return ApiResponse::success([
            'message' => 'Password akun gudang berhasil direset dan seluruh sesi aktif telah dicabut.',
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $actor, $request): array {
            $user = $this->findWarehouseUser($actor, $id);

            $snapshot = [
                'id' => (int) $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'role' => $user->role,
                'accesses' => $user->accessList(),
                'stock_location_id' => $user->stock_location_id !== null ? (int) $user->stock_location_id : null,
                'is_active' => (bool) $user->is_active,
                'store_id' => $user->store_id !== null ? (int) $user->store_id : null,
            ];

            $hasHistory = UserAccountHistory::hasHistory((int) $user->id);

            $this->loginLock->revokeAllSessions($user);

            if ($hasHistory) {
                $user->is_active = false;
                $user->auth_version = ((int) $user->auth_version) + 1;
                $user->save();

                AuditLog::query()->create([
                    'store_id' => $actor->store_id,
                    'actor_id' => $actor->id,
                    'target_id' => $user->id,
                    'target_type' => 'user',
                    'entity_id' => $user->id,
                    'action' => 'warehouse.deactivated_on_delete',
                    'changes' => [
                        'before' => $snapshot,
                        'after' => ['is_active' => false],
                        'has_history' => true,
                        'sessions_revoked' => true,
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                $this->notifications->notifyAdmins(
                    storeId: (int) $actor->store_id,
                    exceptUserId: (int) $actor->id,
                    type: 'warehouse_account.deactivated',
                    title: 'Akun gudang dinonaktifkan',
                    body: "Akun gudang {$snapshot['name']} ({$snapshot['username']}) dinonaktifkan oleh {$actor->name} "
                        .'karena penghapusan permanen tidak bisa dilakukan (sudah ada riwayat).',
                    targetType: 'user',
                    targetId: (int) $snapshot['id'],
                    targetPath: '/admin/pengguna-gudang',
                    dedupeKey: "warehouse_account:{$snapshot['id']}:deactivated:v{$user->auth_version}",
                );

                return [
                    'result' => 'deactivated',
                    'deleted' => false,
                    'deactivated' => true,
                    'has_history' => true,
                    'message' => "Akun gudang \"{$snapshot['name']}\" ({$snapshot['username']}) tidak dihapus permanen karena sudah memiliki riwayat checklist/penyesuaian stok. Akun telah dinonaktifkan dan seluruh sesi aktifnya dicabut agar riwayat tetap utuh.",
                    'user' => $user->toApiArray(),
                ];
            }

            $user->delete();

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_id' => null,
                'target_type' => 'user',
                'entity_id' => $snapshot['id'],
                'action' => 'warehouse.deleted',
                'changes' => [
                    'before' => $snapshot,
                    'has_history' => false,
                    'sessions_revoked' => true,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $this->notifications->notifyAdmins(
                storeId: (int) $actor->store_id,
                exceptUserId: (int) $actor->id,
                type: 'warehouse_account.deleted',
                title: 'Akun gudang dihapus',
                body: "Akun gudang {$snapshot['name']} ({$snapshot['username']}) dihapus permanen oleh {$actor->name}.",
                targetType: 'user',
                targetId: (int) $snapshot['id'],
                targetPath: '/admin/pengguna-gudang',
                dedupeKey: "warehouse_account:{$snapshot['id']}:deleted",
            );

            return [
                'result' => 'deleted',
                'deleted' => true,
                'deactivated' => false,
                'has_history' => false,
                'message' => "Akun gudang \"{$snapshot['name']}\" ({$snapshot['username']}) berhasil dihapus permanen.",
                'user' => $snapshot,
            ];
        });

        return ApiResponse::success($result);
    }

    private function findWarehouseUser(User $actor, int $id): User
    {
        return User::query()
            ->where('store_id', $actor->store_id)
            ->withAccess([User::ROLE_WAREHOUSE, User::ROLE_ADMIN_GUDANG])
            ->lockForUpdate()
            ->findOrFail($id);
    }

    /**
     * Akses admin_gudang wajib terikat satu gudang luar (external)
     * aktif milik store admin yang mengelola; gudang biasa tidak
     * terikat lokasi.
     */
    private function validateLocationBinding(User $actor, bool $isAdminGudang, ?int $stockLocationId): ?JsonResponse
    {
        if (! $isAdminGudang) {
            return null;
        }

        if ($stockLocationId === null) {
            return ApiResponse::error(
                'STOCK_LOCATION_REQUIRED',
                'Akun admin gudang wajib diikat ke satu gudang luar (stock_location_id).',
                422,
            );
        }

        $location = StockLocation::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->where('type', StockLocation::TYPE_EXTERNAL)
            ->where('is_active', true)
            ->find($stockLocationId);

        if ($location === null) {
            return ApiResponse::error(
                'STOCK_LOCATION_INVALID',
                'Gudang luar tidak ditemukan, bukan milik toko ini, atau sedang nonaktif.',
                422,
            );
        }

        return null;
    }
}
