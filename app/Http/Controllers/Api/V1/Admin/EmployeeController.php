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
use App\Support\UsernameTaken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pengelolaan akun karyawan multi-akses oleh admin utama toko yang
 * sama. Satu akun boleh memegang akses sales dan/atau admin_gudang
 * (gudang luar) sekaligus; payload user
 * menyertakan `accesses` (daftar lengkap) dan `role` (role utama,
 * kompatibilitas aplikasi lama).
 *
 * Aturan:
 * - `accesses` wajib minimal satu, hanya subset
 *   [sales, admin_gudang] (role gudang lama warehouse sudah dihapus
 *   dan ditolak validasi); administrator tidak bisa
 *   dibuat/diubah lewat endpoint ini dan tidak pernah muncul di
 *   daftar karyawan.
 * - Akses admin_gudang wajib `stock_location_id` gudang luar aktif
 *   milik store admin yang mengelola. Tanpa akses admin_gudang,
 *   `stock_location_id` selalu disimpan null (nilai kiriman
 *   diabaikan).
 * - Mengubah/mencabut akses tidak mencabut sesi: otorisasi membaca
 *   pivot segar tiap request, jadi akses yang dicabut langsung
 *   ditolak (403) pada request berikutnya sementara akses lain dan
 *   sesi login satu perangkatnya tetap jalan. Frontend perlu
 *   memuat ulang GET /auth/me agar menu mengikuti akses terbaru.
 * - Menonaktifkan, reset password, dan hapus mencabut seluruh sesi
 *   (pola akun sales lama). Hapus akun berriwayat hanya
 *   menonaktifkan agar histori tetap utuh; tanpa riwayat dihapus
 *   permanen.
 * - Reset sesi (reset-session) hanya mencabut sesi login karyawan
 *   (token Sanctum + sesi web) tanpa mengubah data akun/password,
 *   agar karyawan bisa login lagi dengan password yang sama, mis.
 *   saat perangkat lama hilang atau kunci satu perangkat nyangkut.
 *   Admin utama tidak bisa mereset sesinya sendiri lewat endpoint
 *   ini (422).
 *
 * Endpoint akun sales lama (admin/sales) tetap jalan untuk akun
 * satu akses sales; endpoint gudang lama (admin/warehouse-users)
 * ditolak 410 ROLE_WAREHOUSE_REMOVED. Akun admin_gudang hasil
 * konversi gudang lama yang belum terikat ditugaskan di sini dengan
 * PATCH stock_location_id gudang luar aktif.
 */
class EmployeeController extends Controller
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
            'access' => ['nullable', 'string', Rule::in(User::EMPLOYEE_ACCESSES)],
            'stock_location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $query = User::query()
            ->with('accessRecords')
            ->where('store_id', $actor->store_id)
            ->employees()
            ->when(
                ! empty($validated['access']),
                fn ($q) => $q->withAccess($validated['access']),
            )
            ->when(
                ! empty($validated['stock_location_id']),
                fn ($q) => $q->where('stock_location_id', (int) $validated['stock_location_id']),
            )
            ->orderByDesc('id');

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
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
        try {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'username' => ['required', 'string', 'alpha_dash', 'min:3', 'max:64', Rule::unique('users', 'username')],
                'password' => ['required', 'string', 'min:8', 'max:128'],
                'accesses' => ['required', 'array', 'min:1'],
                'accesses.*' => ['string', Rule::in(User::EMPLOYEE_ACCESSES)],
                'stock_location_id' => ['nullable', 'integer', 'min:1'],
                'is_active' => ['nullable', 'boolean'],
            ]);
        } catch (ValidationException $e) {
            // Username duplikat (unik global) diberi kode spesifik
            // agar frontend menampilkan keterangan yang jelas.
            throw_if(($response = UsernameTaken::fromValidationException($e)) === null, $e);

            return $response;
        }

        /** @var User $actor */
        $actor = $request->user();
        $accesses = User::normalizeAccesses($validated['accesses']);
        $stockLocationId = $this->resolveStockLocationId(
            $accesses,
            isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null,
        );

        $locationError = $this->validateLocationBinding($actor, $accesses, $stockLocationId);
        if ($locationError !== null) {
            return $locationError;
        }

        try {
            $employee = DB::transaction(function () use ($validated, $actor, $request, $accesses, $stockLocationId): User {
                $user = new User;
                $user->store_id = $actor->store_id;
                $user->name = $validated['name'];
                $user->username = $validated['username'];
                $user->password = $validated['password'];
                $user->role = User::primaryRoleFor($accesses);
                $user->stock_location_id = $stockLocationId;
                $user->is_active = array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                    ? (bool) $validated['is_active']
                    : true;
                $user->auth_version = 1;
                $user->save();

                $user->syncAccesses($accesses, $stockLocationId);

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_id' => $user->id,
                    'action' => 'employee.created',
                    'changes' => [
                        'after' => $this->snapshot($user),
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                $this->notifications->notifyAdmins(
                    storeId: (int) $actor->store_id,
                    exceptUserId: (int) $actor->id,
                    type: 'employee_account.created',
                    title: 'Akun karyawan baru dibuat',
                    body: "Akun karyawan {$user->name} ({$user->username}) dibuat oleh {$actor->name}.",
                    targetType: 'user',
                    targetId: (int) $user->id,
                    dedupeKey: "employee_account:{$user->id}:created",
                );

                return $user;
            });
        } catch (QueryException $e) {
            // Balapan request bersamaan: constraint unique username
            // di database tetap diterjemahkan ke respons yang sama,
            // bukan error database mentah.
            if (! UsernameTaken::isDatabaseViolation($e)) {
                throw $e;
            }

            return UsernameTaken::response();
        }

        return ApiResponse::success([
            'user' => $employee->toApiArray(),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        // Cari dulu dalam scope store+karyawan agar akun toko lain /
        // administrator selalu 404, apa pun isi payload-nya.
        $existing = $this->employeeQuery($actor)->findOrFail($id);

        try {
            $validated = $request->validate([
                'name' => ['sometimes', 'string', 'max:255'],
                'username' => [
                    'sometimes', 'string', 'alpha_dash', 'min:3', 'max:64',
                    // Abaikan akun ini sendiri: edit tanpa ganti
                    // username tetap lolos; username milik user lain
                    // (toko mana pun) ditolak USERNAME_TAKEN.
                    Rule::unique('users', 'username')->ignore($existing->id),
                ],
                'accesses' => ['sometimes', 'array', 'min:1'],
                'accesses.*' => ['string', Rule::in(User::EMPLOYEE_ACCESSES)],
                'stock_location_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'is_active' => ['sometimes', 'boolean'],
            ]);
        } catch (ValidationException $e) {
            throw_if(($response = UsernameTaken::fromValidationException($e)) === null, $e);

            return $response;
        }

        $accessesProvided = array_key_exists('accesses', $validated);
        $locationProvided = array_key_exists('stock_location_id', $validated);
        $activating = array_key_exists('is_active', $validated) && (bool) $validated['is_active'];

        $finalAccesses = $accessesProvided
            ? User::normalizeAccesses($validated['accesses'])
            : $existing->accessList();
        $finalLocationId = $this->resolveStockLocationId(
            $finalAccesses,
            $locationProvided
                ? (isset($validated['stock_location_id']) ? (int) $validated['stock_location_id'] : null)
                : ($existing->stock_location_id !== null ? (int) $existing->stock_location_id : null),
        );

        // Ikatan gudang luar divalidasi bila akses/lokasi diubah atau
        // akun diaktifkan. Mengubah nama saja tidak boleh terhalang
        // gudang luar yang kebetulan sedang nonaktif; mencabut akses
        // admin_gudang juga selalu boleh (lokasi jadi null).
        if ($accessesProvided || $locationProvided || $activating) {
            $locationError = $this->validateLocationBinding($actor, $finalAccesses, $finalLocationId);
            if ($locationError !== null) {
                return $locationError;
            }
        }

        try {
            $employee = DB::transaction(function () use ($id, $validated, $actor, $request, $finalAccesses, $finalLocationId): User {
                $user = $this->employeeQuery($actor)->lockForUpdate()->findOrFail($id);
                $before = $this->snapshot($user);
                $wasActive = (bool) $user->is_active;

                if (array_key_exists('name', $validated)) {
                    $user->name = $validated['name'];
                }
                if (array_key_exists('username', $validated)) {
                    $user->username = $validated['username'];
                }

                $deactivating = array_key_exists('is_active', $validated) && ! (bool) $validated['is_active'];
                if (array_key_exists('is_active', $validated)) {
                    $user->is_active = (bool) $validated['is_active'];
                }
                if ($deactivating) {
                    $user->auth_version = ((int) $user->auth_version) + 1;
                }

                // Menyimpan role utama + stock_location_id + pivot.
                // Perubahan akses/lokasi tidak mencabut sesi (lihat
                // docblock kelas); hanya penonaktifan yang mencabut.
                $user->syncAccesses($finalAccesses, $finalLocationId);

                if ($deactivating) {
                    $this->loginLock->revokeAllSessions($user);
                }

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_id' => $user->id,
                    'action' => 'employee.updated',
                    'changes' => [
                        'before' => $before,
                        'after' => $this->snapshot($user),
                        'sessions_revoked' => $deactivating,
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                if ($wasActive && $deactivating) {
                    $this->notifications->notifyAdmins(
                        storeId: (int) $actor->store_id,
                        exceptUserId: (int) $actor->id,
                        type: 'employee_account.deactivated',
                        title: 'Akun karyawan dinonaktifkan',
                        body: "Akun karyawan {$user->name} ({$user->username}) dinonaktifkan oleh {$actor->name}.",
                        targetType: 'user',
                        targetId: (int) $user->id,
                        dedupeKey: "employee_account:{$user->id}:deactivated:v{$user->auth_version}",
                    );
                }

                return $user;
            });
        } catch (QueryException $e) {
            if (! UsernameTaken::isDatabaseViolation($e)) {
                throw $e;
            }

            return UsernameTaken::response();
        }

        return ApiResponse::success([
            'user' => $employee->toApiArray(),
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
            $user = $this->employeeQuery($actor)->lockForUpdate()->findOrFail($id);

            $user->password = $validated['password'];
            $user->auth_version = ((int) $user->auth_version) + 1;
            $user->save();

            // Cabut token + sesi web agar kunci login satu perangkat
            // lepas dan karyawan bisa login lagi dengan password baru
            // di perangkat mana pun.
            $this->loginLock->revokeAllSessions($user);

            AuditLog::query()->create([
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'action' => 'employee.password_reset',
                'changes' => [
                    'sessions_revoked' => true,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return ApiResponse::success([
            'message' => 'Password akun karyawan berhasil direset dan seluruh sesi aktif telah dicabut.',
        ]);
    }

    /**
     * Reset sesi login karyawan milik toko administrator yang sedang
     * login, tanpa mengubah data akun maupun passwordnya.
     *
     * Seluruh token Sanctum karyawan dicabut dan sesi webnya
     * diinvalidasi: SESSION_DRIVER=database (default .env.example
     * dan server), jadi baris `sessions` milik karyawan dihapus;
     * `auth_version` juga dinaikkan agar sesi web/token mana pun
     * yang masih membawa versi lama ditolak middleware
     * auth.session_valid (401 SESSION_REPLACED) walau baris sesinya
     * tidak terhapus. Karyawan bisa langsung login lagi dengan
     * password yang sama dan kunci login satu perangkatnya lepas.
     *
     * Karyawan toko lain dan administrator lain tidak ditemukan
     * (404, konsisten endpoint karyawan lain). Admin utama tidak
     * bisa mereset sesinya sendiri lewat endpoint ini (422).
     */
    public function resetSession(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($id === (int) $actor->id) {
            return ApiResponse::error(
                'SELF_SESSION_RESET_FORBIDDEN',
                'Admin utama tidak bisa mereset sesi loginnya sendiri lewat endpoint ini. Gunakan logout untuk keluar dari sesi Anda.',
                422,
            );
        }

        $result = DB::transaction(function () use ($id, $actor, $request): array {
            $user = $this->employeeQuery($actor)->lockForUpdate()->findOrFail($id);

            $revokedTokenCount = $user->tokens()->count();
            $revokedWebSessionCount = Schema::hasTable('sessions')
                ? DB::table('sessions')->where('user_id', $user->id)->count()
                : 0;

            // Password dan data akun tidak disentuh; hanya versi
            // sesi internal yang naik agar sesi lama tidak berlaku.
            $user->auth_version = ((int) $user->auth_version) + 1;
            $user->save();

            $this->loginLock->revokeAllSessions($user);

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_id' => $user->id,
                'target_type' => 'user',
                'entity_id' => $user->id,
                'action' => 'employee.session_reset',
                'changes' => [
                    'sessions_revoked' => true,
                    'revoked_token_count' => $revokedTokenCount,
                    'revoked_web_session_count' => $revokedWebSessionCount,
                    'actor' => [
                        'id' => (int) $actor->id,
                        'name' => $actor->name,
                        'username' => $actor->username,
                    ],
                    'target' => $this->snapshot($user),
                    'reset_at' => now()->toIso8601String(),
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return [
                'message' => "Sesi login karyawan \"{$user->name}\" ({$user->username}) berhasil direset. Seluruh perangkatnya telah dikeluarkan dan karyawan bisa login lagi dengan password yang sama.",
                'user' => $user->toApiArray(),
                'revoked_token_count' => $revokedTokenCount,
                'revoked_web_session_count' => $revokedWebSessionCount,
            ];
        });

        return ApiResponse::success($result);
    }

    /**
     * Hapus akun karyawan milik toko administrator yang sedang login.
     * Karyawan toko lain dan administrator tidak ditemukan (404).
     *
     * Tanpa riwayat: dihapus permanen beserta pivot/token/sesinya.
     * Berriwayat (dari akses mana pun): hanya dinonaktifkan +
     * auth_version naik + sesi dicabut agar histori tetap utuh.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = DB::transaction(function () use ($id, $actor, $request): array {
            $user = $this->employeeQuery($actor)->lockForUpdate()->findOrFail($id);
            $snapshot = $this->snapshot($user);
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
                    'action' => 'employee.deactivated_on_delete',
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
                    type: 'employee_account.deactivated',
                    title: 'Akun karyawan dinonaktifkan',
                    body: "Akun karyawan {$snapshot['name']} ({$snapshot['username']}) dinonaktifkan oleh {$actor->name} "
                        .'karena penghapusan permanen tidak bisa dilakukan (sudah ada riwayat).',
                    targetType: 'user',
                    targetId: (int) $snapshot['id'],
                    dedupeKey: "employee_account:{$snapshot['id']}:deactivated:v{$user->auth_version}",
                );

                return [
                    'result' => 'deactivated',
                    'deleted' => false,
                    'deactivated' => true,
                    'has_history' => true,
                    'message' => "Akun karyawan \"{$snapshot['name']}\" ({$snapshot['username']}) tidak dihapus permanen karena sudah memiliki riwayat transaksi/pesanan/checklist. Akun telah dinonaktifkan dan seluruh sesi aktifnya dicabut agar riwayat tetap utuh.",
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
                'action' => 'employee.deleted',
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
                type: 'employee_account.deleted',
                title: 'Akun karyawan dihapus',
                body: "Akun karyawan {$snapshot['name']} ({$snapshot['username']}) dihapus permanen oleh {$actor->name}.",
                targetType: 'user',
                targetId: (int) $snapshot['id'],
                dedupeKey: "employee_account:{$snapshot['id']}:deleted",
            );

            return [
                'result' => 'deleted',
                'deleted' => true,
                'deactivated' => false,
                'has_history' => false,
                'message' => "Akun karyawan \"{$snapshot['name']}\" ({$snapshot['username']}) berhasil dihapus permanen.",
                'user' => $snapshot,
            ];
        });

        return ApiResponse::success($result);
    }

    private function employeeQuery(User $actor): Builder
    {
        return User::query()
            ->where('store_id', $actor->store_id)
            ->employees();
    }

    /**
     * stock_location_id hanya hidup bersama akses admin_gudang.
     *
     * @param  list<string>  $accesses
     */
    private function resolveStockLocationId(array $accesses, ?int $stockLocationId): ?int
    {
        return in_array(User::ROLE_ADMIN_GUDANG, $accesses, true) ? $stockLocationId : null;
    }

    /**
     * Akses admin_gudang wajib terikat satu gudang luar (external)
     * aktif milik store admin yang mengelola.
     *
     * @param  list<string>  $accesses
     */
    private function validateLocationBinding(User $actor, array $accesses, ?int $stockLocationId): ?JsonResponse
    {
        if (! in_array(User::ROLE_ADMIN_GUDANG, $accesses, true)) {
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

    /**
     * @return array<string, mixed>
     */
    private function snapshot(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role,
            'accesses' => $user->accessList(),
            'stock_location_id' => $user->stock_location_id !== null ? (int) $user->stock_location_id : null,
            'is_active' => (bool) $user->is_active,
            'store_id' => $user->store_id !== null ? (int) $user->store_id : null,
        ];
    }
}
