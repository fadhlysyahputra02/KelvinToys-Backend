<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\SalesLoginLockService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly SalesLoginLockService $loginLock,
    ) {}

    public function webLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string'],
        ]);

        // Browser yang sama yang sudah login sebagai user ini boleh
        // login ulang; sesi browser itu sendiri tidak dihitung kunci.
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
        $currentWebUserId = Auth::guard('web')->id();

        $result = DB::transaction(function () use ($validated, $request, $currentSessionId, $currentWebUserId): array {
            $user = User::query()
                ->where('username', $validated['username'])
                ->lockForUpdate()
                ->first();

            if ($user === null || ! Hash::check($validated['password'], $user->password) || ! $user->is_active) {
                return ['status' => 'invalid'];
            }

            if ($user->isSingleDeviceRole() && $this->loginLock->hasActiveSession(
                $user,
                exceptSessionId: $currentWebUserId === $user->id ? $currentSessionId : null,
            )) {
                return ['status' => 'already_logged_in', 'role' => $user->role];
            }

            Auth::guard('web')->login($user);
            $request->session()->regenerate(true);
            $request->session()->put('auth_version', (int) $user->auth_version);
            // Tulis baris sessions sekarang, masih di dalam transaksi
            // yang mengunci baris user, agar login bersamaan di
            // perangkat lain melihat sesi ini dan ditolak (bukan
            // sama-sama lolos karena baris sesi belum tersimpan).
            $request->session()->save();

            return ['status' => 'ok', 'user' => $user];
        });

        if ($result['status'] === 'invalid') {
            return $this->invalidCredentials();
        }

        if ($result['status'] === 'already_logged_in') {
            return $this->alreadyLoggedIn($result['role'] ?? User::ROLE_SALES);
        }

        return ApiResponse::success([
            'user' => $result['user']->toApiArray(),
        ]);
    }

    public function mobileLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $deviceName = trim((string) ($validated['device_name'] ?? '')) ?: 'android-device';

        // Aplikasi yang sama yang masih memegang token valid boleh
        // login ulang (token lama dirotasi); token itu sendiri tidak
        // dihitung kunci. Tanpa token tersebut, sesi aktif apa pun
        // (token perangkat lain atau sesi web) mengunci login ini.
        $presentedToken = $this->presentedBearerToken($request);

        $result = DB::transaction(function () use ($validated, $deviceName, $presentedToken): array {
            $user = User::query()
                ->where('username', $validated['username'])
                ->lockForUpdate()
                ->first();

            if ($user === null || ! Hash::check($validated['password'], $user->password) || ! $user->is_active) {
                return ['status' => 'invalid'];
            }

            $ownTokenId = $presentedToken !== null
                && (int) $presentedToken->tokenable_id === (int) $user->id
                && (int) $presentedToken->auth_version === (int) $user->auth_version
                && ! $this->loginLock->tokenIsExpired($presentedToken)
                    ? (int) $presentedToken->id
                    : null;

            if ($user->isSingleDeviceRole() && $this->loginLock->hasActiveSession($user, exceptTokenId: $ownTokenId)) {
                return ['status' => 'already_logged_in', 'role' => $user->role];
            }

            if ($ownTokenId !== null) {
                PersonalAccessToken::query()->whereKey($ownTokenId)->delete();
            }

            $expirationMinutes = max(1, (int) config('sanctum.expiration', 1440));
            $expiresAt = now()->addMinutes($expirationMinutes);

            $newToken = $user->createToken(
                name: $deviceName,
                abilities: ['*'],
                expiresAt: $expiresAt,
            );

            $newToken->accessToken->forceFill([
                'auth_version' => (int) $user->auth_version,
            ])->save();

            return [
                'status' => 'ok',
                'token' => $newToken->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => $user->toApiArray(),
            ];
        });

        if ($result['status'] === 'invalid') {
            return $this->invalidCredentials();
        }

        if ($result['status'] === 'already_logged_in') {
            return $this->alreadyLoggedIn($result['role'] ?? User::ROLE_SALES);
        }

        unset($result['status']);

        return ApiResponse::success($result);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success([
            'user' => $user->toApiArray(),
        ]);
    }

    /**
     * Change the authenticated administrator's own password.
     *
     * Bumping auth_version (and deleting the other personal access tokens)
     * revokes every other session, while the session/token performing the
     * change is carried over to the new auth_version so the administrator
     * stays signed in on this device.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed', 'different:current_password'],
            'password_confirmation' => ['required', 'string'],
        ], [
            'current_password.required' => 'Kata sandi saat ini wajib diisi.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi baru minimal 8 karakter.',
            'password.max' => 'Kata sandi baru maksimal 128 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
            'password.different' => 'Kata sandi baru harus berbeda dari kata sandi saat ini.',
            'password_confirmation.required' => 'Konfirmasi kata sandi baru wajib diisi.',
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $currentToken = $actor->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken
            ? $currentToken->id
            : null;

        $updatedUser = DB::transaction(function () use ($validated, $actor, $currentTokenId, $request): User {
            $user = User::query()
                ->lockForUpdate()
                ->findOrFail($actor->id);

            if (! Hash::check($validated['current_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Kata sandi saat ini tidak cocok.'],
                ]);
            }

            $user->password = $validated['password'];
            $user->auth_version = ((int) $user->auth_version) + 1;
            $user->save();

            // Revoke bearer tokens on other devices; keep the current one.
            $user->tokens()
                ->when(
                    $currentTokenId !== null,
                    fn ($query) => $query->whereKeyNot($currentTokenId),
                )
                ->delete();

            if ($currentTokenId !== null) {
                PersonalAccessToken::query()
                    ->whereKey($currentTokenId)
                    ->update(['auth_version' => (int) $user->auth_version]);
            }

            // Revoke web sessions on other browsers; keep the current
            // one (its ID rotates below, after this transaction).
            $this->loginLock->revokeOtherWebSessions(
                $user,
                $currentTokenId === null && $request->hasSession()
                    ? $request->session()->getId()
                    : null,
            );

            AuditLog::query()->create([
                'actor_id' => $user->id,
                'target_id' => $user->id,
                'action' => 'auth.password_changed',
                'changes' => [
                    'sessions_revoked' => true,
                    'current_session_preserved' => true,
                ],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $user;
        });

        if ($currentTokenId === null && $request->hasSession()) {
            // Web cookie session: rotate the session ID and carry this
            // session over to the new auth_version. The guard user and the
            // session password hash must also be refreshed, otherwise
            // Sanctum's AuthenticateSession middleware would treat the
            // changed password as a revoked session on the next request.
            Auth::guard('web')->setUser($updatedUser);
            $request->session()->regenerate(true);
            $request->session()->put('auth_version', (int) $updatedUser->auth_version);

            $passwordHash = $updatedUser->getAuthPassword();
            try {
                $passwordHash = Auth::guard('web')->hashPasswordForCookie($passwordHash);
            } catch (\BadMethodCallException) {
                // Older guards store the raw hash; keep it as-is.
            }
            $request->session()->put(
                'password_hash_'.Auth::getDefaultDriver(),
                $passwordHash,
            );
        }

        return ApiResponse::success([
            'message' => 'Kata sandi berhasil diganti. Sesi di perangkat lain telah dicabut.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            // Menghapus token membebaskan kunci login sales/gudang.
            $token->delete();
        } else {
            $sessionId = $request->hasSession() ? $request->session()->getId() : null;

            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            // Pastikan baris sesi lama benar-benar hilang agar kunci
            // login sales/gudang bebas, apa pun driver sesinya.
            if ($sessionId !== null) {
                DB::table('sessions')->where('id', $sessionId)->delete();
            }
        }

        return ApiResponse::success([
            'message' => 'Berhasil keluar dari sesi.',
        ]);
    }

    private function presentedBearerToken(Request $request): ?PersonalAccessToken
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return null;
        }

        $token = PersonalAccessToken::findToken($bearer);

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    private function invalidCredentials(): JsonResponse
    {
        return ApiResponse::error(
            'INVALID_CREDENTIALS',
            'Username atau password tidak valid.',
            401,
        );
    }

    /**
     * Kunci satu perangkat berlaku konsisten untuk sales dan gudang.
     * Kode sales lama dipertahankan demi kompatibilitas aplikasi yang
     * sudah terpasang; gudang memakai kode generik baru.
     */
    private function alreadyLoggedIn(string $role): JsonResponse
    {
        $label = match ($role) {
            User::ROLE_WAREHOUSE => 'gudang',
            User::ROLE_ADMIN_GUDANG => 'admin gudang',
            default => 'sales',
        };

        return ApiResponse::error(
            $role === User::ROLE_SALES ? 'SALES_ALREADY_LOGGED_IN' : 'ACCOUNT_ALREADY_LOGGED_IN',
            "Akun {$label} ini sedang login di perangkat lain. Logout dulu dari perangkat tersebut, lalu coba lagi.",
            409,
        );
    }
}
