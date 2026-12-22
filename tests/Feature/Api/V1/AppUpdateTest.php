<?php

namespace Tests\Feature\Api\V1;

use Tests\TestCase;

class AppUpdateTest extends TestCase
{
    private const SHA_ARMEABI = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SHA_ARM64 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const SHA_UNIVERSAL = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function completeConfig(array $overrides = []): array
    {
        return array_merge([
            'platform' => 'android',
            'latest_version_code' => '12',
            'latest_version_name' => '1.2.0',
            'min_supported_version_code' => '10',
            'mandatory' => 'true',
            'release_notes' => 'Perbaikan cetak struk.',
            'published_at' => '2026-12-22T18:00:00+07:00',
            'downloads' => [
                'armeabi-v7a' => [
                    'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-armeabi-v7a.apk',
                    'sha256' => self::SHA_ARMEABI,
                    'size_bytes' => '11111111',
                ],
                'arm64-v8a' => [
                    'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-arm64-v8a.apk',
                    'sha256' => self::SHA_ARM64,
                    'size_bytes' => 22222222,
                ],
                'universal' => [
                    'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-universal.apk',
                    'sha256' => strtoupper(self::SHA_UNIVERSAL),
                    'size_bytes' => 33333333,
                ],
            ],
        ], $overrides);
    }

    public function test_unconfigured_manifest_is_safe_and_not_an_error(): void
    {
        config(['app_update' => [
            'platform' => 'android',
            'latest_version_code' => null,
            'latest_version_name' => null,
            'min_supported_version_code' => null,
            'mandatory' => false,
            'release_notes' => null,
            'published_at' => null,
            'downloads' => [
                'armeabi-v7a' => ['url' => null, 'sha256' => null, 'size_bytes' => null],
                'arm64-v8a' => ['url' => null, 'sha256' => null, 'size_bytes' => null],
                'universal' => ['url' => null, 'sha256' => null, 'size_bytes' => null],
            ],
        ]]);

        $response = $this->getJson('/api/v1/app-update');

        $response
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => [
                    'update_available' => false,
                    'platform' => 'android',
                    'latest_version_code' => null,
                    'latest_version_name' => null,
                    'min_supported_version_code' => null,
                    'mandatory' => false,
                    'release_notes' => null,
                    'published_at' => null,
                    'downloads' => [],
                ],
            ]);

        // downloads kosong harus objek JSON {}, bukan array [].
        $this->assertStringContainsString('"downloads":{}', $response->getContent());
    }

    public function test_default_config_without_env_is_unconfigured(): void
    {
        // Tanpa APP_UPDATE_* di .env testing, manifest bawaan harus aman.
        $this->getJson('/api/v1/app-update')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.update_available', false)
            ->assertJsonPath('data.platform', 'android')
            ->assertJsonPath('data.downloads', []);
    }

    public function test_complete_config_publishes_manifest_per_abi(): void
    {
        config(['app_update' => $this->completeConfig()]);

        $this->getJson('/api/v1/app-update')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => [
                    'update_available' => true,
                    'platform' => 'android',
                    'latest_version_code' => 12,
                    'latest_version_name' => '1.2.0',
                    'min_supported_version_code' => 10,
                    'mandatory' => true,
                    'release_notes' => 'Perbaikan cetak struk.',
                    'published_at' => '2026-12-22T18:00:00+07:00',
                    'downloads' => [
                        'armeabi-v7a' => [
                            'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-armeabi-v7a.apk',
                            'sha256' => self::SHA_ARMEABI,
                            'size_bytes' => 11111111,
                        ],
                        'arm64-v8a' => [
                            'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-arm64-v8a.apk',
                            'sha256' => self::SHA_ARM64,
                            'size_bytes' => 22222222,
                        ],
                        'universal' => [
                            'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-universal.apk',
                            // sha256 huruf besar dinormalisasi ke huruf kecil.
                            'sha256' => self::SHA_UNIVERSAL,
                            'size_bytes' => 33333333,
                        ],
                    ],
                ],
            ]);
    }

    public function test_unknown_abi_is_ignored(): void
    {
        $config = $this->completeConfig();
        $config['downloads']['x86_64'] = [
            'url' => 'https://contoh.example.com/app-updates/kelvin-toys-1.2.0-x86_64.apk',
            'sha256' => self::SHA_ARMEABI,
            'size_bytes' => 44444444,
        ];
        config(['app_update' => $config]);

        $response = $this->getJson('/api/v1/app-update')->assertOk();

        $this->assertSame(
            ['armeabi-v7a', 'arm64-v8a', 'universal'],
            array_keys($response->json('data.downloads')),
        );
    }

    public function test_non_https_download_is_dropped_but_valid_abi_still_published(): void
    {
        $config = $this->completeConfig();
        $config['downloads']['armeabi-v7a']['url'] = 'http://contoh.example.com/app-updates/kelvin-toys-1.2.0-armeabi-v7a.apk';
        $config['downloads']['universal']['url'] = 'ftp://contoh.example.com/app-updates/kelvin-toys-1.2.0-universal.apk';
        config(['app_update' => $config]);

        $response = $this->getJson('/api/v1/app-update')->assertOk();

        $response->assertJsonPath('data.update_available', true);
        $this->assertSame(['arm64-v8a'], array_keys($response->json('data.downloads')));
    }

    public function test_invalid_sha256_and_size_are_dropped(): void
    {
        $config = $this->completeConfig();
        $config['downloads']['armeabi-v7a']['sha256'] = 'bukan-hex';
        $config['downloads']['arm64-v8a']['size_bytes'] = -1;
        $config['downloads']['universal']['size_bytes'] = 'besar';
        config(['app_update' => $config]);

        // Semua unduhan tidak valid: tidak ada update yang diterbitkan.
        $this->getJson('/api/v1/app-update')
            ->assertOk()
            ->assertJsonPath('data.update_available', false)
            ->assertJsonPath('data.latest_version_code', null)
            ->assertJsonPath('data.downloads', []);
    }

    public function test_min_supported_is_clamped_and_invalid_published_at_becomes_null(): void
    {
        config(['app_update' => $this->completeConfig([
            'min_supported_version_code' => 99,
            'mandatory' => false,
            'published_at' => 'bukan-tanggal',
        ])]);

        $this->getJson('/api/v1/app-update')
            ->assertOk()
            ->assertJsonPath('data.update_available', true)
            ->assertJsonPath('data.min_supported_version_code', 12)
            ->assertJsonPath('data.mandatory', false)
            ->assertJsonPath('data.published_at', null);
    }

    public function test_app_update_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/app-update')->assertOk();
        }

        $this->getJson('/api/v1/app-update')
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'RATE_LIMITED');
    }
}
