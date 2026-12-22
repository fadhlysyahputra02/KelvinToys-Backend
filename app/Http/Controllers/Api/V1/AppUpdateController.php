<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AppUpdateService;
use Illuminate\Http\JsonResponse;

class AppUpdateController extends Controller
{
    /**
     * Manifest update in-app Android (publik, tanpa auth).
     *
     * Aplikasi mengecek endpoint ini sebelum/sesudah login untuk tahu ada
     * APK baru atau tidak. Bila belum ada rilis yang dikonfigurasi di .env,
     * balasannya update_available=false dengan manifest kosong, bukan error.
     */
    public function __invoke(AppUpdateService $appUpdate): JsonResponse
    {
        $manifest = $appUpdate->manifest();

        // downloads harus selalu objek JSON ({} saat kosong), bukan [].
        $manifest['downloads'] = (object) $manifest['downloads'];

        return response()->json([
            'success' => true,
            'data' => $manifest,
        ]);
    }
}
