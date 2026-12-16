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
                'Sesi Anda telah berakhir. Silakan masuk kembali.',
                401,
            );
        }

        if (! in_array($user->role, $roles, true)) {
            return ApiResponse::error(
                'FORBIDDEN',
                'Anda tidak memiliki izin untuk melakukan tindakan ini.',
                403,
            );
        }

        return $next($request);
    }
}
