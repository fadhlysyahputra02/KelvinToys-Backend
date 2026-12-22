<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Menyusun manifest update in-app Android dari config/app_update.php.
 *
 * Config berasal dari .env yang diisi manual saat rilis, jadi semua nilai
 * disanitasi di sini: hanya ABI yang dikenal, URL HTTPS, sha256 hex 64
 * karakter, dan size_bytes integer >= 0 yang diterbitkan. Bila manifest
 * belum lengkap (versi tidak valid atau tidak ada unduhan valid), hasilnya
 * manifest kosong yang aman dengan update_available=false, bukan error.
 */
class AppUpdateService
{
    /** @var list<string> */
    public const SUPPORTED_ABIS = ['armeabi-v7a', 'arm64-v8a', 'universal'];

    /**
     * @return array{
     *     update_available: bool,
     *     platform: string,
     *     latest_version_code: int|null,
     *     latest_version_name: string|null,
     *     min_supported_version_code: int|null,
     *     mandatory: bool,
     *     release_notes: string|null,
     *     published_at: string|null,
     *     downloads: array<string, array{url: string, sha256: string, size_bytes: int}>
     * }
     */
    public function manifest(): array
    {
        $config = config('app_update', []);
        $config = is_array($config) ? $config : [];

        $latestVersionCode = $this->positiveInt($config['latest_version_code'] ?? null);
        $latestVersionName = $this->nonEmptyString($config['latest_version_name'] ?? null);
        $downloads = $this->sanitizeDownloads($config['downloads'] ?? null);

        if ($latestVersionCode === null || $latestVersionName === null || $downloads === []) {
            return $this->emptyManifest();
        }

        $minSupported = $this->nonNegativeInt($config['min_supported_version_code'] ?? null) ?? 0;

        return [
            'update_available' => true,
            'platform' => 'android',
            'latest_version_code' => $latestVersionCode,
            'latest_version_name' => $latestVersionName,
            // Batas minimum tidak boleh melewati versi terbaru; kalau
            // terisi lebih besar, pengguna tidak akan pernah bisa lolos.
            'min_supported_version_code' => min($minSupported, $latestVersionCode),
            'mandatory' => $this->boolean($config['mandatory'] ?? false),
            'release_notes' => $this->nonEmptyString($config['release_notes'] ?? null),
            'published_at' => $this->publishedAt($config['published_at'] ?? null),
            'downloads' => $downloads,
        ];
    }

    /**
     * @return array{
     *     update_available: bool,
     *     platform: string,
     *     latest_version_code: null,
     *     latest_version_name: null,
     *     min_supported_version_code: null,
     *     mandatory: bool,
     *     release_notes: null,
     *     published_at: null,
     *     downloads: array<string, never>
     * }
     */
    private function emptyManifest(): array
    {
        return [
            'update_available' => false,
            'platform' => 'android',
            'latest_version_code' => null,
            'latest_version_name' => null,
            'min_supported_version_code' => null,
            'mandatory' => false,
            'release_notes' => null,
            'published_at' => null,
            'downloads' => [],
        ];
    }

    /**
     * @return array<string, array{url: string, sha256: string, size_bytes: int}>
     */
    private function sanitizeDownloads(mixed $downloads): array
    {
        if (! is_array($downloads)) {
            return [];
        }

        $sanitized = [];

        foreach (self::SUPPORTED_ABIS as $abi) {
            $entry = $downloads[$abi] ?? null;

            if (! is_array($entry)) {
                continue;
            }

            $url = $this->httpsUrl($entry['url'] ?? null);
            $sha256 = $this->sha256($entry['sha256'] ?? null);
            $sizeBytes = $this->nonNegativeInt($entry['size_bytes'] ?? null);

            if ($url === null || $sha256 === null || $sizeBytes === null) {
                continue;
            }

            $sanitized[$abi] = [
                'url' => $url,
                'sha256' => $sha256,
                'size_bytes' => $sizeBytes,
            ];
        }

        return $sanitized;
    }

    private function httpsUrl(mixed $value): ?string
    {
        $url = $this->nonEmptyString($value);

        if ($url === null || preg_match('/\s/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    private function sha256(mixed $value): ?string
    {
        $sha256 = $this->nonEmptyString($value);

        if ($sha256 === null) {
            return null;
        }

        $sha256 = strtolower($sha256);

        return preg_match('/^[a-f0-9]{64}$/', $sha256) === 1 ? $sha256 : null;
    }

    private function publishedAt(mixed $value): ?string
    {
        $publishedAt = $this->nonEmptyString($value);

        if ($publishedAt === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($publishedAt)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private function boolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function positiveInt(mixed $value): ?int
    {
        $int = $this->nonNegativeInt($value);

        return $int !== null && $int > 0 ? $int : null;
    }

    private function nonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }
}
