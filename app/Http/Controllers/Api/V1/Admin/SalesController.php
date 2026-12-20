<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AppNotificationService;
use App\Services\SalesLoginLockService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalesController extends Controller
{
    /**
     * Tabel/kolom yang menandai akun sales sudah punya riwayat penting.
     *
     * Daftar ini mencakup seluruh foreign key ke `users` yang bersifat
     * restrict (menghapus user akan ditolak database) ditambah kolom
     * referensi user tanpa foreign key (`sales_returns.sales_owner_id`)
     * dan audit log tempat sales menjadi aktor (foreign key-nya
     * nullOnDelete, tetapi atribusi tindakannya tidak boleh hilang).
     *
     * Sengaja TIDAK dihitung sebagai riwayat:
     * - `audit_logs.target_id` (mis. audit `sales.created`): foreign key
     *   nullOnDelete dan snapshot nama/username tersimpan di `changes`,
     *   kalau ini dihitung akun yang dibuat lewat API tidak akan pernah
     *   bisa dihapus permanen.
     * - `personal_access_tokens` dan `sessions`: hanya sesi login,
     *   dicabut/dihapus pada kedua jalur penghapusan.
     *
     * @var array<string, list<string>>
     */
    private const HISTORY_REFERENCES = [
        'orders' => ['owner_id', 'confirmed_by', 'last_revised_by', 'cancelled_by', 'finalized_by'],
        'sales' => ['sales_owner_id', 'finalized_by'],
        'sale_payments' => ['recorded_by'],
        'sales_returns' => ['sales_owner_id', 'created_by'],
        'sales_return_refunds' => ['recorded_by'],
        'sales_return_inspections' => ['inspected_by'],
        'stock_reservations' => ['owner_id', 'released_by'],
        'stock_holds' => ['owner_id'],
        'stock_receipts' => ['created_by'],
        'stock_movements' => ['actor_id'],
        'stock_operations' => ['actor_id'],
        'product_cost_histories' => ['actor_id'],
        'idempotency_keys' => ['actor_id'],
        'audit_logs' => ['actor_id'],
    ];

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

            $this->notifications->notifyAdmins(
                storeId: (int) $actor->store_id,
                exceptUserId: (int) $actor->id,
                type: 'sales_account.created',
                title: 'Akun sales baru dibuat',
                body: "Akun sales {$user->name} ({$user->username}) dibuat oleh {$actor->name}.",
                targetType: 'user',
                targetId: (int) $user->id,
                targetPath: '/admin/pengguna-sales',
                dedupeKey: "sales_account:{$user->id}:created",
            );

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
                // Cabut token + sesi web agar kunci login sales lepas.
                $this->loginLock->revokeAllSessions($user);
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

            if ($beforeStatus && ! $newStatus) {
                $this->notifications->notifyAdmins(
                    storeId: (int) $actor->store_id,
                    exceptUserId: (int) $actor->id,
                    type: 'sales_account.deactivated',
                    title: 'Akun sales dinonaktifkan',
                    body: "Akun sales {$user->name} ({$user->username}) dinonaktifkan oleh {$actor->name}.",
                    targetType: 'user',
                    targetId: (int) $user->id,
                    targetPath: '/admin/pengguna-sales',
                    dedupeKey: "sales_account:{$user->id}:deactivated:v{$user->auth_version}",
                );
            }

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

            // Cabut token + sesi web agar kunci login sales lepas dan
            // sales bisa login lagi dengan password baru di perangkat
            // mana pun.
            $this->loginLock->revokeAllSessions($user);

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

    /**
     * Hapus akun sales milik toko administrator yang sedang login.
     *
     * Sales toko lain, administrator, dan diri sendiri tidak ditemukan
     * oleh query ini (404), sama seperti endpoint sales lainnya.
     *
     * Dua jalur berdasarkan riwayat (lihat HISTORY_REFERENCES):
     * - Tanpa riwayat: akun dihapus permanen beserta token/sesinya.
     * - Berriwayat: akun tidak dihapus agar histori transaksi/pesanan/
     *   audit tetap utuh; akun dinonaktifkan, `auth_version` dinaikkan,
     *   dan seluruh token/sesi dicabut sehingga keluar dari daftar aktif.
     *
     * Kedua jalur tercatat di audit log dengan snapshot nama/username.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $actor, $request): array {
            $user = User::query()
                ->where('store_id', $actor->store_id)
                ->where('role', User::ROLE_SALES)
                ->lockForUpdate()
                ->findOrFail($id);

            $snapshot = [
                'id' => (int) $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'role' => $user->role,
                'is_active' => (bool) $user->is_active,
                'store_id' => $user->store_id !== null ? (int) $user->store_id : null,
            ];

            $hasHistory = $this->hasHistory((int) $user->id);

            // Cabut seluruh sesi pada kedua jalur.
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
                    'action' => 'sales.deactivated_on_delete',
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
                    type: 'sales_account.deactivated',
                    title: 'Akun sales dinonaktifkan',
                    body: "Akun sales {$snapshot['name']} ({$snapshot['username']}) dinonaktifkan oleh {$actor->name} "
                        .'karena penghapusan permanen tidak bisa dilakukan (sudah ada riwayat).',
                    targetType: 'user',
                    targetId: (int) $snapshot['id'],
                    targetPath: '/admin/pengguna-sales',
                    dedupeKey: "sales_account:{$snapshot['id']}:deactivated:v{$user->auth_version}",
                );

                return [
                    'result' => 'deactivated',
                    'deleted' => false,
                    'deactivated' => true,
                    'has_history' => true,
                    'message' => "Akun sales \"{$snapshot['name']}\" ({$snapshot['username']}) tidak dihapus permanen karena sudah memiliki riwayat transaksi/pesanan. Akun telah dinonaktifkan dan seluruh sesi aktifnya dicabut agar riwayat tetap utuh.",
                    'user' => $user->toApiArray(),
                ];
            }

            $user->delete();

            // target_id dikosongkan karena user sudah tidak ada (foreign
            // key); identitasnya tetap terlacak lewat entity_id + snapshot.
            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_id' => null,
                'target_type' => 'user',
                'entity_id' => $snapshot['id'],
                'action' => 'sales.deleted',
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
                type: 'sales_account.deleted',
                title: 'Akun sales dihapus',
                body: "Akun sales {$snapshot['name']} ({$snapshot['username']}) dihapus permanen oleh {$actor->name}.",
                targetType: 'user',
                targetId: (int) $snapshot['id'],
                targetPath: '/admin/pengguna-sales',
                dedupeKey: "sales_account:{$snapshot['id']}:deleted",
            );

            return [
                'result' => 'deleted',
                'deleted' => true,
                'deactivated' => false,
                'has_history' => false,
                'message' => "Akun sales \"{$snapshot['name']}\" ({$snapshot['username']}) berhasil dihapus permanen.",
                'user' => $snapshot,
            ];
        });

        return ApiResponse::success($result);
    }

    private function hasHistory(int $userId): bool
    {
        foreach (self::HISTORY_REFERENCES as $table => $columns) {
            $exists = DB::table($table)
                ->where(function ($query) use ($columns, $userId): void {
                    foreach ($columns as $column) {
                        $query->orWhere($column, $userId);
                    }
                })
                ->exists();

            if ($exists) {
                return true;
            }
        }

        return false;
    }
}
