<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_cannot_access_admin_endpoints(): void
    {
        $sales = User::factory()->sales()->create();
        $token = $sales->createToken('sales-phone')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/admin/sales')
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($token)
            ->withHeaders(['X-Role' => 'administrator'])
            ->postJson('/api/v1/admin/sales', [
                'name' => 'Blocked',
                'username' => 'blocked_sales',
                'password' => 'SecretPass123!',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_administrator_can_create_list_update_toggle_status_and_reset_password_for_sales(): void
    {
        $admin = User::factory()->administrator()->create();
        $adminToken = $admin->createToken('admin-device')->plainTextToken;

        // Create sales (even if role=administrator is injected, role must remain sales)
        $createResponse = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/sales', [
                'name' => 'Budi Sales',
                'username' => 'budi_sales',
                'password' => 'InitialPass123!',
                'role' => 'administrator',
            ]);

        $createResponse
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.name', 'Budi Sales')
            ->assertJsonPath('data.user.username', 'budi_sales')
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.is_active', true)
            ->assertJsonMissingPath('data.user.password');

        $salesId = (int) $createResponse->json('data.user.id');

        // Unique username validation: kode spesifik yang sama
        // seperti endpoint karyawan, bukan pesan generik.
        $duplicate = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/sales', [
                'name' => 'Duplicate',
                'username' => 'budi_sales',
                'password' => 'InitialPass123!',
            ]);
        $duplicate->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.')
            ->assertJsonPath('error.details.username.0', 'Username sudah terpakai.');
        $this->assertStringNotContainsString('SQLSTATE', $duplicate->getContent());
        $this->assertStringNotContainsString('UNIQUE constraint', $duplicate->getContent());
        $this->assertStringNotContainsString('Duplicate entry', $duplicate->getContent());
        $this->assertSame(1, User::query()->where('username', 'budi_sales')->count());

        // Paginated list
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/sales?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.username', 'budi_sales');

        // Update name
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/sales/{$salesId}", [
                'name' => 'Budi Santoso',
            ])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Budi Santoso');

        // Sales logs in via mobile
        $this->app['auth']->forgetGuards();
        $salesLogin = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'budi_sales',
            'password' => 'InitialPass123!',
        ])->assertOk();
        $salesToken = (string) $salesLogin->json('data.token');

        // Reset password revokes sales active session
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/sales/{$salesId}/reset-password", [
                'password' => 'NewStrongPass123!',
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // Login with new password succeeds
        $this->app['auth']->forgetGuards();
        $salesLogin2 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'budi_sales',
            'password' => 'NewStrongPass123!',
        ])->assertOk();
        $salesToken2 = (string) $salesLogin2->json('data.token');

        // Deactivate sales revokes active session (and returns ACCOUNT_DISABLED for active web session)
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/sales/{$salesId}/status", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.user.is_active', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken2)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // Verify audit logs do not contain passwords
        $logs = AuditLog::query()->where('target_id', $salesId)->get();
        $this->assertGreaterThanOrEqual(4, $logs->count());
        $serialized = json_encode($logs->toArray());
        $this->assertStringNotContainsString('InitialPass123!', (string) $serialized);
        $this->assertStringNotContainsString('NewStrongPass123!', (string) $serialized);
    }

    public function test_disabled_user_with_existing_web_session_receives_account_disabled(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'web_disabled_check',
            'password' => Hash::make('SecretPass123!'),
            'is_active' => true,
        ]);

        $csrf = $this->withHeaders(['Origin' => 'http://localhost:3000'])->get('/sanctum/csrf-cookie');
        $xsrf = urldecode((string) $csrf->getCookie('XSRF-TOKEN', false)?->getValue());

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'X-XSRF-TOKEN' => $xsrf,
        ])->postJson('/api/v1/auth/web/login', [
            'username' => 'web_disabled_check',
            'password' => 'SecretPass123!',
        ])->assertOk();

        $sales->is_active = false;
        $sales->save();

        $this->actingAs($sales->fresh(), 'web')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'ACCOUNT_DISABLED');
    }

    public function test_create_admin_artisan_command_creates_administrator(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Nama tampilan administrator', 'Owner Kelvin')
            ->expectsQuestion('Username login administrator', 'owner_kelvin')
            ->expectsQuestion('Password administrator (minimal 8 karakter)', 'OwnerStrongPass123!')
            ->expectsQuestion('Konfirmasi password administrator', 'OwnerStrongPass123!')
            ->assertSuccessful();

        $admin = User::query()->where('username', 'owner_kelvin')->first();
        $this->assertNotNull($admin);
        $this->assertSame(User::ROLE_ADMINISTRATOR, $admin->role);
        $this->assertTrue($admin->is_active);
    }
}
