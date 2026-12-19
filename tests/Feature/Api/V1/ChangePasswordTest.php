<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(string $username = 'admin_ganti_password'): User
    {
        return User::factory()->administrator()->create([
            'username' => $username,
            'password' => Hash::make('AdminPass123!'),
        ]);
    }

    private function mobileLoginToken(string $username, string $password = 'AdminPass123!'): string
    {
        $response = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => $username,
            'password' => $password,
            'device_name' => 'Perangkat Uji',
        ])->assertOk();

        return (string) $response->json('data.token');
    }

    public function test_administrator_can_change_password_via_web_session_and_stays_signed_in(): void
    {
        $admin = $this->createAdmin();

        // A bearer token on "another device" exists before the change.
        $otherToken = $this->mobileLoginToken('admin_ganti_password');
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];

        // Sign in through the web cookie session.
        $csrf = $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->get('/sanctum/csrf-cookie');
        $xsrf = urldecode((string) $csrf->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'admin_ganti_password',
            'password' => 'AdminPass123!',
        ])->assertOk();

        $versionBefore = (int) $admin->fresh()->auth_version;

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf,
        ])->postJson('/api/v1/auth/change-password', [
            'current_password' => 'AdminPass123!',
            'password' => 'PasswordBaru456!',
            'password_confirmation' => 'PasswordBaru456!',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'data.message',
                'Kata sandi berhasil diganti. Sesi di perangkat lain telah dicabut.',
            );

        $admin->refresh();
        $this->assertTrue(Hash::check('PasswordBaru456!', $admin->password));
        $this->assertFalse(Hash::check('AdminPass123!', $admin->password));
        $this->assertSame($versionBefore + 1, (int) $admin->auth_version);
        $this->assertSame((int) $admin->auth_version, (int) session('auth_version'));

        // The current web session stays signed in.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'admin_ganti_password');

        // The other device's token is revoked.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultHeaders = [];
        $this->withToken($otherToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $audit = AuditLog::query()
            ->where('action', 'auth.password_changed')
            ->where('actor_id', $admin->id)
            ->where('target_id', $admin->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString(
            'PasswordBaru456!',
            (string) json_encode($audit->changes),
        );
    }

    public function test_administrator_can_change_password_via_bearer_token_and_other_sessions_are_revoked(): void
    {
        $admin = $this->createAdmin('admin_token');
        $currentToken = $this->mobileLoginToken('admin_token');
        $otherToken = $this->mobileLoginToken('admin_token');
        $oldVersion = (int) $admin->fresh()->auth_version;

        $this->app['auth']->forgetGuards();
        $this->withToken($currentToken)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'AdminPass123!',
                'password' => 'PasswordBaru456!',
                'password_confirmation' => 'PasswordBaru456!',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        // The token used for the change keeps working.
        $this->app['auth']->forgetGuards();
        $this->withToken($currentToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'admin_token');

        // The other token is revoked.
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // A web session carrying the old auth_version is rejected.
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withSession(['auth_version' => $oldVersion])
            ->actingAs($admin->fresh(), 'web')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'SESSION_REPLACED');

        // The old password no longer logs in; the new one does.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'admin_token',
            'password' => 'AdminPass123!',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'admin_token',
            'password' => 'PasswordBaru456!',
        ])->assertOk();
    }

    public function test_wrong_current_password_is_rejected_without_changing_password(): void
    {
        $admin = $this->createAdmin('admin_salah');
        $token = $this->mobileLoginToken('admin_salah');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'BukanPasswordSaya!',
                'password' => 'PasswordBaru456!',
                'password_confirmation' => 'PasswordBaru456!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath(
                'error.details.current_password.0',
                'Kata sandi saat ini tidak cocok.',
            );

        $this->assertTrue(Hash::check('AdminPass123!', $admin->fresh()->password));
    }

    public function test_confirmation_mismatch_same_password_and_short_password_are_rejected(): void
    {
        $admin = $this->createAdmin('admin_validasi');
        $token = $this->mobileLoginToken('admin_validasi');

        $cases = [
            [
                'payload' => [
                    'current_password' => 'AdminPass123!',
                    'password' => 'PasswordBaru456!',
                    'password_confirmation' => 'PasswordLain789!',
                ],
                'field' => 'password',
                'message' => 'Konfirmasi kata sandi baru tidak cocok.',
            ],
            [
                'payload' => [
                    'current_password' => 'AdminPass123!',
                    'password' => 'AdminPass123!',
                    'password_confirmation' => 'AdminPass123!',
                ],
                'field' => 'password',
                'message' => 'Kata sandi baru harus berbeda dari kata sandi saat ini.',
            ],
            [
                'payload' => [
                    'current_password' => 'AdminPass123!',
                    'password' => 'pendek',
                    'password_confirmation' => 'pendek',
                ],
                'field' => 'password',
                'message' => 'Kata sandi baru minimal 8 karakter.',
            ],
        ];

        foreach ($cases as $case) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)
                ->postJson('/api/v1/auth/change-password', $case['payload'])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_ERROR')
                ->assertJsonPath(
                    'error.details.'.$case['field'].'.0',
                    $case['message'],
                );
        }

        $this->assertTrue(Hash::check('AdminPass123!', $admin->fresh()->password));
    }

    public function test_sales_user_is_forbidden_from_changing_password(): void
    {
        User::factory()->sales()->create([
            'username' => 'sales_ganti',
            'password' => Hash::make('SalesPass123!'),
        ]);
        $token = $this->mobileLoginToken('sales_ganti', 'SalesPass123!');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'SalesPass123!',
                'password' => 'PasswordBaru456!',
                'password_confirmation' => 'PasswordBaru456!',
            ])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_guest_is_rejected_from_changing_password(): void
    {
        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'AdminPass123!',
            'password' => 'PasswordBaru456!',
            'password_confirmation' => 'PasswordBaru456!',
        ])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }
}
