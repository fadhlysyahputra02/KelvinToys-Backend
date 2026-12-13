<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::error(
                'UNAUTHENTICATED',
                'Autentikasi diperlukan.',
                401,
            );
        }

        if (! in_array($user->role, $roles, true)) {
            return ApiResponse::error(
                'FORBIDDEN',
                'Anda tidak memiliki hak akses untuk tindakan ini.',
                403,
            );
        }

        return $next($request);
    }
}
