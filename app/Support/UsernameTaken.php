<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Respons spesifik untuk username yang sudah dipakai akun lain.
 *
 * Username unik global (kolom `users.username` unique, tanpa
 * pemisahan per toko), jadi endpoint buat/edit akun karyawan dan
 * endpoint akun sales lama memakai kode/pesan yang sama persis agar
 * frontend bisa menampilkan keterangan yang jelas, bukan pesan
 * validasi generik. Detail per field tetap mengikuti struktur error
 * API yang sudah dipakai (`error.details.username`).
 */
class UsernameTaken
{
    public const CODE = 'USERNAME_TAKEN';

    public const MESSAGE = 'Username sudah terpakai.';

    /**
     * @param  array<string, mixed>  $details
     */
    public static function response(array $details = []): JsonResponse
    {
        if ($details === []) {
            $details = ['username' => [self::MESSAGE]];
        }

        return ApiResponse::error(self::CODE, self::MESSAGE, 422, $details);
    }

    /**
     * Ubah kegagalan validasi `unique` pada username menjadi
     * respons USERNAME_TAKEN. Error field lain (bila ada) tetap
     * disertakan di details; kegagalan validasi tanpa username
     * duplikat mengembalikan null agar ditangani handler generik.
     */
    public static function fromValidationException(ValidationException $e): ?JsonResponse
    {
        $failed = $e->validator?->failed() ?? [];
        $usernameRules = array_change_key_case($failed['username'] ?? [], CASE_LOWER);

        if (! array_key_exists('unique', $usernameRules)) {
            return null;
        }

        $details = $e->errors();
        $details['username'] = [self::MESSAGE];

        return self::response($details);
    }

    /**
     * Deteksi pelanggaran unique `users.username` dari database
     * (mis. dua request bersamaan lolos validasi lalu salah satu
     * ditolak constraint). Hanya pelanggaran username yang diubah
     * menjadi USERNAME_TAKEN; error database lain diteruskan apa
     * adanya oleh pemanggil dan tidak dibocorkan sebagai pesan ini.
     */
    public static function isDatabaseViolation(QueryException $e): bool
    {
        $isUniqueViolation = $e instanceof UniqueConstraintViolationException
            || in_array((string) $e->getCode(), ['23000', '23505'], true);

        return $isUniqueViolation
            && str_contains(strtolower($e->getMessage()), 'username');
    }
}
