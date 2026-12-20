<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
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

    private function webLoginAttempt(string $username, string $password): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->flushSession();

        $csrf = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf = urldecode((string) $csrf->getCookie('XSRF-TOKEN', false)?->getValue());

        return $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => $username,
            'password' => $password,
        ]);
    }

    private function mobileLoginAttempt(string $username, string $password, ?string $bearerToken = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->flushSession();

        $request = $bearerToken !== null ? $this->withToken($bearerToken) : $this;

        return $request->postJson('/api/v1/auth/mobile/login', [
            'username' => $username,
            'password' => $password,
            'device_name' => 'Android-uji',
        ]);
    }

    public function test_sales_second_login_is_rejected_until_first_device_logs_out(): void
    {
        User::factory()->sales()->create([
            'username' => 'single_session_sales',
            'password' => Hash::make('SecretPass123!'),
        ]);

        // Perangkat pertama (Android) login.
        $token1 = (string) $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertOk()
            ->json('data.token');

        // Perangkat kedua (Android lain maupun Web) ditolak dan sesi
        // pertama tidak terganggu.
        $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->webLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($token1)->getJson('/api/v1/auth/me')->assertOk();

        // Setelah perangkat pertama logout, perangkat lain bisa login.
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->postJson('/api/v1/auth/logout')->assertOk();

        $token2 = (string) $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertOk()
            ->json('data.token');
        $this->assertNotSame($token1, $token2);

        // Login ulang dari aplikasi yang sama (membawa token aktifnya)
        // diizinkan dan token lama dirotasi.
        $token3 = (string) $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!', $token2)
            ->assertOk()
            ->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($token2)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($token3)->postJson('/api/v1/auth/logout')->assertOk();

    }

    public function test_active_web_session_locks_sales_login_and_expired_sessions_do_not(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'single_session_sales',
            'password' => Hash::make('SecretPass123!'),
        ]);

        // Sesi Web aktif (baris sessions) mengunci login mobile
        // dan Web lain.
        DB::table('sessions')->insert([
            'id' => 'sesi-web-perangkat-utama',
            'user_id' => $sales->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'browser-uji',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);

        $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->webLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        // Sesi web yang sudah kedaluwarsa (lewat SESSION_LIFETIME
        // tanpa aktivitas) tidak mengunci selamanya.
        DB::table('sessions')
            ->where('id', 'sesi-web-perangkat-utama')
            ->update([
                'last_activity' => now()
                    ->subMinutes(((int) config('session.lifetime', 120)) + 1)
                    ->timestamp,
            ]);

        $token4 = (string) $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertOk()
            ->json('data.token');

        // Token yang sudah kedaluwarsa juga tidak mengunci.
        DB::table('personal_access_tokens')
            ->where('tokenable_id', $sales->id)
            ->update(['expires_at' => now()->subMinute()]);

        $this->mobileLoginAttempt('single_session_sales', 'SecretPass123!')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($token4)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_real_web_login_session_row_locks_mobile_login(): void
    {
        // Production memakai SESSION_DRIVER=database; buktikan baris
        // sessions yang ditulis login web benar-benar mengunci.
        config(['session.driver' => 'database']);
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');

        $sales = User::factory()->sales()->create([
            'username' => 'sales_web_asli',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $this->webLoginAttempt('sales_web_asli', 'SecretPass123!')->assertOk();
        $this->assertDatabaseHas('sessions', ['user_id' => $sales->id]);

        $this->mobileLoginAttempt('sales_web_asli', 'SecretPass123!')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

    }

    public function test_sales_login_lock_is_freed_by_admin_password_reset_and_deactivation(): void
    {
        $admin = User::factory()->administrator()->create();
        $adminToken = $admin->createToken('admin-device')->plainTextToken;

        $sales = User::factory()->sales()->create([
            'username' => 'sales_dikunci',
            'password' => Hash::make('SecretPass123!'),
        ]);
        // Sesi web aktif yang harus ikut dicabut saat reset/nonaktif.
        DB::table('sessions')->insert([
            'id' => 'sesi-web-sales-dikunci',
            'user_id' => $sales->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'browser-uji',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);

        $this->mobileLoginAttempt('sales_dikunci', 'SecretPass123!')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        // Reset password oleh admin mencabut sesi dan membebaskan kunci.
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$sales->id}/reset-password", [
                'password' => 'PasswordBaru123!',
            ])
            ->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-web-sales-dikunci']);

        $token = (string) $this->mobileLoginAttempt('sales_dikunci', 'PasswordBaru123!')
            ->assertOk()
            ->json('data.token');

        $this->mobileLoginAttempt('sales_dikunci', 'PasswordBaru123!')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        // Dinonaktifkan: sesi dicabut; diaktifkan lagi: bisa login.
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/sales/{$sales->id}/status", ['is_active' => false])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/sales/{$sales->id}/status", ['is_active' => true])
            ->assertOk();

        $this->mobileLoginAttempt('sales_dikunci', 'PasswordBaru123!')->assertOk();
    }

    public function test_stale_sales_session_logout_does_not_revoke_active_session(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'sales_logout_race',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $token = (string) $this->mobileLoginAttempt('sales_logout_race', 'SecretPass123!')
            ->assertOk()
            ->json('data.token');

        // Sesi web lama dengan auth_version basi (mis. sebelum reset
        // password) tidak bisa logout atas nama sesi aktif.
        $csrf = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf = urldecode((string) $csrf->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withSession(['auth_version' => ((int) $sales->auth_version) + 99])
            ->actingAs($sales->fresh(), 'web')
            ->withHeaders([
                'Origin' => 'http://localhost:3000',
                'X-XSRF-TOKEN' => $xsrf,
            ])
            ->postJson('/api/v1/auth/logout')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_REPLACED');

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->flushSession();
        $this->withToken($token)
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
