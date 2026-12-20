<?php

namespace App\Services;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kunci satu perangkat untuk akun sales.
 *
 * Sales yang masih punya sesi aktif tidak bisa login di perangkat lain;
 * login baru ditolak (bukan menendang sesi lama) sampai perangkat utama
 * logout. Administrator tidak dibatasi sama sekali.
 *
 * Sumber kebenaran sesi aktif adalah tabel yang sudah ada, tanpa kolom
 * kunci baru:
 * - Android: baris `personal_access_tokens` milik user dengan
 *   `auth_version` yang masih cocok dan belum kedaluwarsa
 *   (`expires_at`, atau `created_at` + `sanctum.expiration` untuk token
 *   lama tanpa `expires_at`).
 * - Web: baris `sessions` milik user yang `last_activity`-nya masih di
 *   dalam `session.lifetime`. Ini mensyaratkan SESSION_DRIVER=database
 *   (sudah menjadi default `.env.example` dan production).
 *
 * Anti terkunci permanen: kunci otomatis lepas saat sesi kedaluwarsa —
 * token mobile maksimal `SANCTUM_TOKEN_EXPIRATION` menit sejak login
 * (default 1440 = 24 jam) dan sesi web maksimal `SESSION_LIFETIME`
 * menit tanpa aktivitas (480 = 8 jam pada `.env.example`). Jadi bila
 * aplikasi terhapus/browser ditutup tanpa logout, sales paling lama
 * menunggu batas itu; admin juga bisa langsung membebaskan dengan
 * reset password atau menonaktifkan lalu mengaktifkan kembali akun
 * (keduanya mencabut token + baris sesi, lihat revokeAllSessions()).
 *
 * Pemeriksaan harus dilakukan di dalam transaksi yang mengunci baris
 * user (lockForUpdate) agar dua login bersamaan tidak sama-sama lolos.
 */
class SalesLoginLockService
{
    /**
     * Apakah user masih punya sesi aktif selain sesi pemanggil sendiri
     * ($exceptTokenId untuk token perangkat yang sama yang sedang
     * login ulang, $exceptSessionId untuk browser yang sama).
     *
     * Sesi/token kedaluwarsa sekalian dibersihkan agar tidak menumpuk
     * dan tidak mengunci selamanya.
     */
    public function hasActiveSession(User $user, ?int $exceptTokenId = null, ?string $exceptSessionId = null): bool
    {
        $this->pruneExpiredTokens($user);
        $this->pruneExpiredWebSessions($user);

        $hasActiveToken = $user->tokens()
            ->where('auth_version', (int) $user->auth_version)
            ->when($exceptTokenId !== null, fn ($query) => $query->whereKeyNot($exceptTokenId))
            ->get()
            ->contains(fn (PersonalAccessToken $token): bool => ! $this->tokenIsExpired($token));

        if ($hasActiveToken) {
            return true;
        }

        if (! Schema::hasTable('sessions')) {
            return false;
        }

        return DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('last_activity', '>', $this->webSessionCutoffTimestamp())
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->exists();
    }

    /**
     * Cabut seluruh sesi user (token mobile + sesi web) sehingga kunci
     * login lepas. Dipakai saat akun dinonaktifkan, password direset
     * admin, atau akun dihapus.
     */
    public function revokeAllSessions(User $user): void
    {
        $user->tokens()->delete();

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
    }

    /**
     * Cabut sesi lain selain sesi yang sedang dipakai (ganti password
     * sendiri: perangkat ini tetap login, perangkat lain dicabut).
     */
    public function revokeOtherWebSessions(User $user, ?string $exceptSessionId): void
    {
        if (! Schema::hasTable('sessions')) {
            return;
        }

        DB::table('sessions')
            ->where('user_id', $user->id)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }

    public function tokenIsExpired(PersonalAccessToken $token): bool
    {
        if ($token->expires_at !== null) {
            return $token->expires_at->lessThanOrEqualTo(now());
        }

        $expirationMinutes = (int) config('sanctum.expiration', 1440);
        if ($expirationMinutes <= 0) {
            return false;
        }

        return $token->created_at === null
            || $token->created_at->copy()->addMinutes($expirationMinutes)->lessThanOrEqualTo(now());
    }

    private function pruneExpiredTokens(User $user): void
    {
        $expiredIds = $user->tokens()
            ->get()
            ->filter(fn (PersonalAccessToken $token): bool => $this->tokenIsExpired($token))
            ->pluck('id');

        if ($expiredIds->isNotEmpty()) {
            PersonalAccessToken::query()->whereIn('id', $expiredIds)->delete();
        }
    }

    private function pruneExpiredWebSessions(User $user): void
    {
        if (! Schema::hasTable('sessions')) {
            return;
        }

        DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('last_activity', '<=', $this->webSessionCutoffTimestamp())
            ->delete();
    }

    private function webSessionCutoffTimestamp(): int
    {
        $lifetimeMinutes = max(1, (int) config('session.lifetime', 120));

        return now()->subMinutes($lifetimeMinutes)->timestamp;
    }
}
