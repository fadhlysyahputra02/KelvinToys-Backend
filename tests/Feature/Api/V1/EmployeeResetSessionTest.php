<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Reset sesi login karyawan oleh admin utama
 * (POST /admin/employees/{id}/reset-session): seluruh token
 * Sanctum dicabut dan sesi web (baris `sessions`, driver database)
 * diinvalidasi, tanpa mengubah data akun/password. Karyawan bisa
 * login lagi dengan password yang sama.
 */
class EmployeeResetSessionTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $employee;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create([
            'name' => 'Admin Utama',
            'username' => 'admin_utama',
        ]);
        $this->employee = User::factory()->sales()->inStore($this->store)->create([
            'name' => 'Sari Sales',
            'username' => 'sari_sales',
            'password' => Hash::make('SecretPass123!'),
        ]);
        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function mobileLogin(string $username, string $password): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->postJson('/api/v1/auth/mobile/login', [
            'username' => $username,
            'password' => $password,
        ]);
    }

    public function test_reset_session_revokes_tokens_and_web_sessions_without_changing_password(): void
    {
        // Karyawan login mobile: token aktif dan kunci satu
        // perangkat mengunci login berikutnya.
        $login = $this->mobileLogin('sari_sales', 'SecretPass123!')->assertOk();
        $oldToken = (string) $login->json('data.token');
        $this->as($oldToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->mobileLogin('sari_sales', 'SecretPass123!')->assertStatus(409);

        // Sesi web aktif karyawan (baris sessions, driver database).
        DB::table('sessions')->insert([
            'id' => 'sesi-web-sari',
            'user_id' => $this->employee->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'browser-uji',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);

        $passwordHashBefore = $this->employee->fresh()->password;
        $authVersionBefore = (int) $this->employee->fresh()->auth_version;

        $response = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/employees/{$this->employee->id}/reset-session")
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->employee->id)
            ->assertJsonPath('data.user.username', 'sari_sales')
            ->assertJsonPath('data.revoked_web_session_count', 1);
        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.revoked_token_count'));

        // Token lama ditolak, baris sesi web hilang, tidak ada token
        // tersisa, dan auth_version naik agar sesi versi lama apa
        // pun ditolak middleware.
        $this->as($oldToken)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-web-sari']);
        $this->assertSame(0, $this->employee->fresh()->tokens()->count());
        $this->assertSame($authVersionBefore + 1, (int) $this->employee->fresh()->auth_version);

        // Data akun dan password tidak berubah.
        $after = $this->employee->fresh();
        $this->assertSame($passwordHashBefore, $after->password);
        $this->assertTrue(Hash::check('SecretPass123!', $after->password));
        $this->assertSame('Sari Sales', $after->name);
        $this->assertSame('sari_sales', $after->username);
        $this->assertTrue((bool) $after->is_active);
        $this->assertSame(['sales'], $after->accessList());

        // Login ulang dengan password yang sama bisa (kunci satu
        // perangkat lepas) dan token barunya jalan.
        $relogin = $this->mobileLogin('sari_sales', 'SecretPass123!')->assertOk();
        $newToken = (string) $relogin->json('data.token');
        $this->assertNotSame($oldToken, $newToken);
        $this->as($newToken)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'sari_sales');

        // Audit tercatat: pelaku, target (nama + username), waktu.
        $audit = AuditLog::withoutGlobalScopes()
            ->where('action', 'employee.session_reset')
            ->where('actor_id', $this->admin->id)
            ->where('target_id', $this->employee->id)
            ->first();
        $this->assertNotNull($audit, 'Audit log employee.session_reset harus tercatat.');
        $this->assertNotNull($audit->created_at);
        $this->assertSame('Admin Utama', $audit->changes['actor']['name']);
        $this->assertSame('admin_utama', $audit->changes['actor']['username']);
        $this->assertSame('Sari Sales', $audit->changes['target']['name']);
        $this->assertSame('sari_sales', $audit->changes['target']['username']);
        $this->assertTrue($audit->changes['sessions_revoked']);
        $this->assertArrayHasKey('reset_at', $audit->changes);
    }

    public function test_admin_cannot_reset_own_session(): void
    {
        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/employees/{$this->admin->id}/reset-session")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SELF_SESSION_RESET_FORBIDDEN');

        // Sesi admin sendiri tidak ikut tercabut dan tidak ada audit
        // reset untuk penolakan ini.
        $this->as($this->adminToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'employee.session_reset',
            'target_id' => $this->admin->id,
        ]);
    }

    public function test_reset_session_store_isolation_and_role_guard(): void
    {
        $login = $this->mobileLogin('sari_sales', 'SecretPass123!')->assertOk();
        $employeeToken = (string) $login->json('data.token');

        // Admin toko lain: karyawan toko ini tidak ditemukan (404,
        // konsisten endpoint karyawan lain) dan sesinya utuh.
        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)->create();
        $adminBToken = $adminB->createToken('admin-b')->plainTextToken;

        $this->as($adminBToken)
            ->postJson("/api/v1/admin/employees/{$this->employee->id}/reset-session")
            ->assertNotFound();
        $this->as($employeeToken)->getJson('/api/v1/auth/me')->assertOk();

        // Administrator lain di toko yang sama bukan karyawan: 404.
        $otherAdmin = User::factory()->administrator()->inStore($this->store)->create();
        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/employees/{$otherAdmin->id}/reset-session")
            ->assertNotFound();

        // Karyawan sendiri (bukan admin utama) ditolak 403, tanpa
        // login ditolak 401.
        $this->as($employeeToken)
            ->postJson("/api/v1/admin/employees/{$this->employee->id}/reset-session")
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();
        $this->postJson("/api/v1/admin/employees/{$this->employee->id}/reset-session")
            ->assertStatus(401);

        // Semua penolakan di atas tidak mencabut sesi karyawan.
        $this->as($employeeToken)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'employee.session_reset',
            'target_id' => $this->employee->id,
        ]);
    }
}
