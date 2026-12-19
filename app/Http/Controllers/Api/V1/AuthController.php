<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function webLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string'],
        ]);

        $user = $this->authenticateAndRotateSalesSession(
            $validated['username'],
            $validated['password'],
        );

        if ($user === null) {
            return ApiResponse::error(
                'INVALID_CREDENTIALS',
                'Username atau password tidak valid.',
                401,
            );
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('auth_version', (int) $user->auth_version);

        return ApiResponse::success([
            'user' => $user->toApiArray(),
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

        $result = DB::transaction(function () use ($validated, $deviceName): ?array {
            $user = User::query()
                ->where('username', $validated['username'])
                ->lockForUpdate()
                ->first();

            if ($user === null || ! Hash::check($validated['password'], $user->password) || ! $user->is_active) {
                return null;
            }

            if ($user->isSales()) {
                $user->increment('auth_version');
                $user->refresh();
                $user->tokens()->delete();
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
                'token' => $newToken->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => $user->toApiArray(),
            ];
        });

        if ($result === null) {
            return ApiResponse::error(
                'INVALID_CREDENTIALS',
                'Username atau password tidak valid.',
                401,
            );
        }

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
            $request->session()->regenerate();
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
            $token->delete();
        } else {
            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return ApiResponse::success([
            'message' => 'Berhasil keluar dari sesi.',
        ]);
    }

    private function authenticateAndRotateSalesSession(string $username, string $password): ?User
    {
        return DB::transaction(function () use ($username, $password): ?User {
            $user = User::query()
                ->where('username', $username)
                ->lockForUpdate()
                ->first();

            if ($user === null || ! Hash::check($password, $user->password) || ! $user->is_active) {
                return null;
            }

            if ($user->isSales()) {
                $user->increment('auth_version');
                $user->refresh();
                $user->tokens()->delete();
            }

            return $user;
        });
    }
}
