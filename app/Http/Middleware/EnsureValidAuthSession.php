<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidAuthSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::error(
                'UNAUTHENTICATED',
                'Sesi Anda telah berakhir. Silakan masuk kembali.',
                401,
            );
        }

        $token = $user->currentAccessToken();
        $isBearerToken = $token instanceof PersonalAccessToken;

        if (! $user->is_active) {
            $this->revokeCurrentContext($request, $isBearerToken ? $token : null);

            return ApiResponse::error(
                'ACCOUNT_DISABLED',
                'Akun Anda sedang dinonaktifkan. Hubungi administrator.',
                401,
            );
        }

        $expectedVersion = (int) $user->auth_version;
        $actualVersion = $isBearerToken
            ? (int) $token->auth_version
            : ($request->hasSession() ? (int) $request->session()->get('auth_version', 0) : 0);

        if ($actualVersion !== $expectedVersion) {
            $this->revokeCurrentContext($request, $isBearerToken ? $token : null);

            return ApiResponse::error(
                'SESSION_REPLACED',
                'Akun ini digunakan untuk masuk di perangkat lain.',
                401,
            );
        }

        return $next($request);
    }

    private function revokeCurrentContext(Request $request, ?PersonalAccessToken $token): void
    {
        if ($token !== null) {
            $token->delete();

            return;
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
