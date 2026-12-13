<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_login_succeeds_via_session_without_returning_bearer_token(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'sales_web',
            'password' => Hash::make('SecretPass123!'),
        ]);

        // 1. Call /sanctum/csrf-cookie to obtain XSRF-TOKEN cookie
        $csrfResponse = $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/',
        ])->get('/sanctum/csrf-cookie');

        $csrfResponse->assertNoContent();
        $xsrfToken = urldecode((string) $csrfResponse->getCookie('XSRF-TOKEN', false)?->getValue());

        $response = $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/',
            'X-XSRF-TOKEN' => $xsrfToken,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'sales_web',
            'password' => 'SecretPass123!',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $sales->id)
            ->assertJsonPath('data.user.username', 'sales_web')
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonMissingPath('data.user.auth_version');

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'sales_web');
    }

    public function test_web_login_without_csrf_token_is_rejected_with_419_when_csrf_is_active(): void
    {
        if ($this->app->runningUnitTests()) {
            $this->markTestSkipped('Framework skips ValidateCsrfToken when APP_ENV=testing; verified on testing.mysql.');
        }

        User::factory()->sales()->create([
            'username' => 'csrf_sales',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/',
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'csrf_sales',
            'password' => 'SecretPass123!',
        ])
            ->assertStatus(419)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'CSRF_TOKEN_MISMATCH');
    }

    public function test_mobile_login_succeeds_and_returns_expiring_bearer_token(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'sales_mobile',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $response = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_mobile',
            'password' => 'SecretPass123!',
            'device_name' => 'Xiaomi Redmi Note',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $sales->id)
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonMissingPath('data.user.auth_version');

        $token = (string) $response->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertNotEmpty($response->json('data.expires_at'));

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'sales_mobile');
    }

    public function test_wrong_password_and_inactive_user_return_generic_invalid_credentials(): void
    {
        User::factory()->sales()->create([
            'username' => 'active_sales',
            'password' => Hash::make('CorrectPass123!'),
            'is_active' => true,
        ]);

        User::factory()->sales()->inactive()->create([
            'username' => 'disabled_sales',
            'password' => Hash::make('CorrectPass123!'),
        ]);

        $wrongPassword = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'active_sales',
            'password' => 'WrongPass123!',
        ]);

        $disabledAccount = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'disabled_sales',
            'password' => 'CorrectPass123!',
        ]);

        $unknownUser = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'non_existent_user',
            'password' => 'CorrectPass123!',
        ]);

        foreach ([$wrongPassword, $disabledAccount, $unknownUser] as $res) {
            $res->assertStatus(401)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        }
    }

    public function test_sales_new_login_replaces_old_session_across_all_platform_combinations(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'single_session_sales',
            'password' => Hash::make('SecretPass123!'),
        ]);

        // 1. Web -> Web
        $csrf1 = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf1 = urldecode((string) $csrf1->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf1,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'single_session_sales',
            'password' => 'SecretPass123!',
        ])->assertOk();

        $oldWebSessionVersion = (int) session('auth_version');

        // Simulate second Web login on another browser (directly rotating auth_version via mobile/web)
        $this->withSession(['auth_version' => $oldWebSessionVersion])
            ->actingAs($sales->fresh(), 'web')
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // New Web login rotates auth_version
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $csrf2 = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf2 = urldecode((string) $csrf2->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf2,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'single_session_sales',
            'password' => 'SecretPass123!',
        ])->assertOk();

        $newWebVersion = (int) session('auth_version');
        $this->assertGreaterThan($oldWebSessionVersion, $newWebVersion);

        // Old Web session with oldWebSessionVersion is rejected with SESSION_REPLACED
        $this->withSession(['auth_version' => $oldWebSessionVersion])
            ->actingAs($sales->fresh(), 'web')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_REPLACED');

        // 2. Web -> Android: Android login invalidates previous Web session
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $androidLogin1 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'single_session_sales',
            'password' => 'SecretPass123!',
            'device_name' => 'Android-1',
        ])->assertOk();
        $androidToken1 = (string) $androidLogin1->json('data.token');

        $this->withSession(['auth_version' => $newWebVersion])
            ->actingAs($sales->fresh(), 'web')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_REPLACED');

        // 3. Android -> Android: Second Android login invalidates first Android token
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $androidLogin2 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'single_session_sales',
            'password' => 'SecretPass123!',
            'device_name' => 'Android-2',
        ])->assertOk();
        $androidToken2 = (string) $androidLogin2->json('data.token');

        $this->withToken($androidToken1)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultHeaders = [];
        $this->withToken($androidToken2)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // 4. Android -> Web: Web login invalidates Android-2 token
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $csrf3 = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf3 = urldecode((string) $csrf3->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf3,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'single_session_sales',
            'password' => 'SecretPass123!',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultHeaders = [];
        $this->withToken($androidToken2)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_old_sales_session_logout_does_not_revoke_newest_session(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'sales_logout_race',
            'password' => Hash::make('SecretPass123!'),
        ]);

        // Login 1 (Web)
        $csrf = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf = urldecode((string) $csrf->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'sales_logout_race',
            'password' => 'SecretPass123!',
        ])->assertOk();
        $oldVersion = (int) session('auth_version');

        // Login 2 (Mobile)
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $mobileRes = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_logout_race',
            'password' => 'SecretPass123!',
        ])->assertOk();
        $newestToken = (string) $mobileRes->json('data.token');

        // Old Web session tries to call /auth/logout
        $csrfOld = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrfOld = urldecode((string) $csrfOld->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withSession(['auth_version' => $oldVersion])
            ->actingAs($sales->fresh(), 'web')
            ->withHeaders([
                'Origin' => 'http://localhost:3000',
                'X-XSRF-TOKEN' => $xsrfOld,
            ])
            ->postJson('/api/v1/auth/logout')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_REPLACED');

        // Newest mobile session must still be active
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($newestToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'sales_logout_race');
    }

    public function test_administrator_supports_multiple_sessions_and_logout_only_revokes_current(): void
    {
        User::factory()->administrator()->create([
            'username' => 'multi_admin',
            'password' => Hash::make('AdminPass123!'),
        ]);

        $login1 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'multi_admin',
            'password' => 'AdminPass123!',
            'device_name' => 'Admin-Phone-1',
        ])->assertOk();
        $token1 = (string) $login1->json('data.token');

        $login2 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'multi_admin',
            'password' => 'AdminPass123!',
            'device_name' => 'Admin-Phone-2',
        ])->assertOk();
        $token2 = (string) $login2->json('data.token');

        // Both tokens work
        $this->withToken($token1)->getJson('/api/v1/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->getJson('/api/v1/auth/me')->assertOk();

        // Logout token1 only revokes token1
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_login_rate_limiting_returns_429_after_excessive_attempts(): void
    {
        User::factory()->sales()->create([
            'username' => 'rate_limited_user',
            'password' => Hash::make('SecretPass123!'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/mobile/login', [
                'username' => 'rate_limited_user',
                'password' => 'WrongPassword!',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'rate_limited_user',
            'password' => 'WrongPassword!',
        ])
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'RATE_LIMITED');
    }
}
