<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gerbang otorisasi endpoint berdasarkan role/akses.
 *
 * Administrator lolos hanya lewat users.role. Akun karyawan lolos
 * bila salah satu akses pivot-nya (sales/warehouse/admin_gudang)
 * termasuk yang diminta route, sehingga akun multi-akses bisa
 * memakai endpoint tiap aksesnya dan pencabutan satu akses langsung
 * menolak request berikutnya ke endpoint akses itu (403) tanpa
 * mengganggu akses lain yang masih dipegang.
 */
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

        if (! $this->allowed($user, $roles)) {
            return ApiResponse::error(
                'FORBIDDEN',
                'Anda tidak memiliki izin untuk melakukan tindakan ini.',
                403,
            );
        }

        return $next($request);
    }

    /**
     * @param  list<string>  $roles
     */
    private function allowed(User $user, array $roles): bool
    {
        if ($user->isAdministrator()) {
            return in_array(User::ROLE_ADMINISTRATOR, $roles, true);
        }

        return array_intersect($user->accessList(), $roles) !== [];
    }
}
