<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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
