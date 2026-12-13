<?php

namespace Tests\Feature\Api\V1;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_endpoint_returns_expected_payload(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => [
                    'service' => 'kelvin-toys-api',
                    'status' => 'ok',
                ],
            ]);
    }

    public function test_health_endpoint_does_not_expose_internal_or_secret_fields(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk();
        $data = $response->json('data');

        $this->assertSame(['service', 'status'], array_keys($data));
    }

    public function test_cors_single_allowed_origin_on_get_and_options_preflight(): void
    {
        config([
            'cors.allowed_origins' => ['http://localhost:3000'],
            'cors.supports_credentials' => false,
        ]);

        $allowedGet = $this->withHeaders([
            'Origin' => 'http://localhost:3000',
        ])->getJson('/api/v1/health');

        $allowedGet
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $allowedPreflight = $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/v1/health');

        $allowedPreflight
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
            ->assertHeader('Access-Control-Allow-Methods')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_cors_single_allowed_origin_does_not_grant_unlisted_origin(): void
    {
        config([
            'cors.allowed_origins' => ['http://localhost:3000'],
            'cors.supports_credentials' => false,
        ]);

        $unlistedOrigin = 'https://untrusted.example.com';

        $unlistedGet = $this->withHeaders([
            'Origin' => $unlistedOrigin,
        ])->getJson('/api/v1/health');

        $unlistedGet
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        // Fruitcake CorsService returns the single static allowed origin; it must never
        // reflect the unlisted caller origin or return wildcard '*'.
        $acaoGet = $unlistedGet->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame($unlistedOrigin, $acaoGet);
        $this->assertNotSame('*', $acaoGet);

        $unlistedPreflight = $this->withHeaders([
            'Origin' => $unlistedOrigin,
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/v1/health');

        $unlistedPreflight
            ->assertNoContent()
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $acaoPreflight = $unlistedPreflight->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame($unlistedOrigin, $acaoPreflight);
        $this->assertNotSame('*', $acaoPreflight);
    }

    public function test_cors_multiple_allowed_origins_on_get_and_options_preflight(): void
    {
        config([
            'cors.allowed_origins' => ['http://localhost:3000', 'http://127.0.0.1:3000'],
            'cors.supports_credentials' => false,
        ]);

        foreach (['http://localhost:3000', 'http://127.0.0.1:3000'] as $origin) {
            $this->withHeaders(['Origin' => $origin])
                ->getJson('/api/v1/health')
                ->assertOk()
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeaderMissing('Access-Control-Allow-Credentials');

            $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'GET',
            ])
                ->options('/api/v1/health')
                ->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Methods')
                ->assertHeaderMissing('Access-Control-Allow-Credentials');
        }
    }

    public function test_cors_multiple_allowed_origins_omits_allow_header_for_unlisted_origin(): void
    {
        config([
            'cors.allowed_origins' => ['http://localhost:3000', 'http://127.0.0.1:3000'],
            'cors.supports_credentials' => false,
        ]);

        $unlistedOrigin = 'https://untrusted.example.com';

        $this->withHeaders(['Origin' => $unlistedOrigin])
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $this->withHeaders([
            'Origin' => $unlistedOrigin,
            'Access-Control-Request-Method' => 'GET',
        ])
            ->options('/api/v1/health')
            ->assertNoContent()
            ->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Access-Control-Allow-Methods')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_cors_with_credentials_enabled_returns_allow_credentials_only_for_allowed_origin(): void
    {
        config([
            'cors.allowed_origins' => ['http://localhost:3000', 'http://localhost:8080'],
            'cors.supports_credentials' => true,
        ]);

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
        ])
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $this->withHeaders([
            'Origin' => 'https://untrusted.example.com',
        ])
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }
}
