<?php

/*
|--------------------------------------------------------------------------
| Manifest update in-app Android
|--------------------------------------------------------------------------
|
| Diisi lewat .env di VPS saat merilis APK baru; APK-nya sendiri di-hosting
| statis di public/app-updates/ dan tidak masuk repo. Selama nilai di bawah
| kosong/tidak valid, GET /api/v1/app-update membalas update_available=false
| dengan manifest kosong yang aman (bukan error).
|
| Contoh pengisian ada di .env.example (bagian APP_UPDATE_*).
|
*/

return [
    'platform' => 'android',

    // versionCode Android (integer > 0) dan versionName, mis. 12 dan "1.2.0".
    'latest_version_code' => env('APP_UPDATE_LATEST_VERSION_CODE'),
    'latest_version_name' => env('APP_UPDATE_LATEST_VERSION_NAME'),

    // Versi tertua yang masih boleh dipakai; di bawah ini update wajib.
    // Kosong/0 berarti tidak ada batas minimum.
    'min_supported_version_code' => env('APP_UPDATE_MIN_SUPPORTED_VERSION_CODE'),

    // true bila semua pengguna di bawah latest_version_code wajib update.
    'mandatory' => env('APP_UPDATE_MANDATORY', false),

    'release_notes' => env('APP_UPDATE_RELEASE_NOTES'),

    // ISO 8601, mis. 2026-12-22T18:00:00+07:00.
    'published_at' => env('APP_UPDATE_PUBLISHED_AT'),

    // Unduhan per ABI. Hanya URL HTTPS, sha256 hex 64 karakter, dan
    // size_bytes integer >= 0 yang diterbitkan; entri tidak valid dibuang.
    'downloads' => [
        'armeabi-v7a' => [
            'url' => env('APP_UPDATE_DOWNLOAD_ARMEABI_V7A_URL'),
            'sha256' => env('APP_UPDATE_DOWNLOAD_ARMEABI_V7A_SHA256'),
            'size_bytes' => env('APP_UPDATE_DOWNLOAD_ARMEABI_V7A_SIZE_BYTES'),
        ],
        'arm64-v8a' => [
            'url' => env('APP_UPDATE_DOWNLOAD_ARM64_V8A_URL'),
            'sha256' => env('APP_UPDATE_DOWNLOAD_ARM64_V8A_SHA256'),
            'size_bytes' => env('APP_UPDATE_DOWNLOAD_ARM64_V8A_SIZE_BYTES'),
        ],
        'universal' => [
            'url' => env('APP_UPDATE_DOWNLOAD_UNIVERSAL_URL'),
            'sha256' => env('APP_UPDATE_DOWNLOAD_UNIVERSAL_SHA256'),
            'size_bytes' => env('APP_UPDATE_DOWNLOAD_UNIVERSAL_SIZE_BYTES'),
        ],
    ],
];
