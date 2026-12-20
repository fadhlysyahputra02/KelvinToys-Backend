<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase;

    private function createAdminToken(): array
    {
        $admin = User::factory()->administrator()->create();
        $token = $admin->createToken('admin-device')->plainTextToken;

        return [$admin, $token];
    }

    private function createSalesToken(): array
    {
        $sales = User::factory()->sales()->create();
        $token = $sales->createToken('sales-device')->plainTextToken;

        return [$sales, $token];
    }

    public function test_administrator_can_create_update_and_toggle_customer_status_with_record_preserved(): void
    {
        [$admin, $adminToken] = $this->createAdminToken();

        $createRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/customers', [
                'name' => '  Toko   Mainan   Jaya  ',
            ]);

        $createRes
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.customer.name', 'Toko Mainan Jaya')
            ->assertJsonPath('data.customer.is_active', true)
            ->assertJsonPath('data.customer.version', 1)
            ->assertJsonMissingPath('data.customer.normalized_name')
            ->assertJsonMissingPath('data.customer.orders')
            ->assertJsonMissingPath('data.customer.total_spent');

        $customerId = (int) $createRes->json('data.customer.id');

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$customerId}", [
                'version' => 1,
                'name' => '  Toko  Mainan  Jaya  Abadi ',
                'acknowledge_similar_name' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.customer.name', 'Toko Mainan Jaya Abadi')
            ->assertJsonPath('data.customer.version', 2);

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$customerId}/status", [
                'version' => 2,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.customer.is_active', false)
            ->assertJsonPath('data.customer.version', 3);

        // Record still exists in database after deactivation (no hard delete)
        $this->assertDatabaseHas('customers', [
            'id' => $customerId,
            'name' => 'Toko Mainan Jaya Abadi',
            'is_active' => false,
        ]);

        $audits = AuditLog::query()
            ->where('target_type', 'customer')
            ->where('entity_id', $customerId)
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $audits);
        $this->assertSame(['customer.created', 'customer.updated', 'customer.status_updated'], $audits->pluck('action')->all());
        $this->assertSame($admin->id, $audits[0]->actor_id);
    }

    public function test_sales_can_read_active_customers_only_and_cannot_mutate(): void
    {
        [, $adminToken] = $this->createAdminToken();
        [, $salesToken] = $this->createSalesToken();

        $active = Customer::query()->create([
            'name' => 'Toko Ceria',
            'normalized_name' => 'toko ceria',
            'is_active' => true,
            'version' => 1,
        ]);

        $inactive = Customer::query()->create([
            'name' => 'Toko Nonaktif',
            'normalized_name' => 'toko nonaktif',
            'is_active' => false,
            'version' => 1,
        ]);

        // Sales can list & view active customer
        $listRes = $this->withToken($salesToken)
            ->getJson('/api/v1/customers?is_active=0')
            ->assertOk();

        $this->assertSame(1, $listRes->json('data.pagination.total'));
        $this->assertSame($active->id, $listRes->json('data.items.0.id'));

        $this->withToken($salesToken)
            ->getJson("/api/v1/customers/{$active->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.name', 'Toko Ceria');

        // Sales cannot view inactive customer by ID
        $this->withToken($salesToken)
            ->getJson("/api/v1/customers/{$inactive->id}")
            ->assertStatus(404);

        // Admin can view inactive customer by ID
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->getJson("/api/v1/customers/{$inactive->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.is_active', false);

        // Sales rejected for all mutations
        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken)
            ->postJson('/api/v1/admin/customers', ['name' => 'Blocked'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($salesToken)
            ->patchJson("/api/v1/admin/customers/{$active->id}", ['version' => 1, 'name' => 'Blocked'])
            ->assertStatus(403);

        $this->withToken($salesToken)
            ->patchJson("/api/v1/admin/customers/{$active->id}/status", ['version' => 1, 'is_active' => false])
            ->assertStatus(403);
    }

    public function test_name_is_required_and_similar_name_requires_acknowledgement(): void
    {
        [, $adminToken] = $this->createAdminToken();

        // Empty / whitespace-only name fails validation
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/customers', ['name' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Acknowledgement does NOT bypass required name validation
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/customers', [
                'name' => '',
                'acknowledge_similar_name' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $first = Customer::query()->create([
            'name' => 'Bintang Mainan',
            'normalized_name' => 'bintang mainan',
            'is_active' => true,
            'version' => 1,
        ]);

        // Duplicate / similar name triggers confirmation with id & is_active
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/customers', ['name' => 'Bintang Mainan'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SIMILAR_NAME_CONFIRMATION_REQUIRED')
            ->assertJsonPath('error.details.candidates.0.id', $first->id)
            ->assertJsonPath('error.details.candidates.0.is_active', true);

        // With acknowledge_similar_name=true, second record with same name is allowed with distinct ID
        $second = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/customers', [
                'name' => 'Bintang Mainan',
                'acknowledge_similar_name' => true,
            ])
            ->assertStatus(201);

        $this->assertNotSame($first->id, $second->json('data.customer.id'));

        // Updating self to same normalized name does not conflict with self
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$first->id}", [
                'version' => 1,
                'name' => 'Bintang  Mainan',
            ])
            ->assertOk();
    }

    public function test_pagination_search_filter_and_version_conflict(): void
    {
        [, $adminToken] = $this->createAdminToken();

        $c1 = Customer::query()->create([
            'name' => 'Alpha Toys',
            'normalized_name' => 'alpha toys',
            'is_active' => true,
            'version' => 1,
        ]);

        Customer::query()->create([
            'name' => 'Beta Toys',
            'normalized_name' => 'beta toys',
            'is_active' => false,
            'version' => 1,
        ]);

        Customer::query()->create([
            'name' => 'Alpha Kids',
            'normalized_name' => 'alpha kids',
            'is_active' => true,
            'version' => 1,
        ]);

        $searchRes = $this->withToken($adminToken)
            ->getJson('/api/v1/customers?search=Alpha&per_page=1&sort_by=name&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.items.0.name', 'Alpha Kids');

        $this->assertNotEmpty($searchRes->json('data.items'));

        // Version conflict
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$c1->id}", [
                'version' => 1,
                'name' => 'Alpha Toys Updated',
                'acknowledge_similar_name' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.customer.version', 2);

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/customers/{$c1->id}", [
                'version' => 1,
                'name' => 'Stale Overwrite',
                'acknowledge_similar_name' => true,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_CONFLICT')
            ->assertJsonPath('error.details.current_version', 2);

        $this->assertSame('Alpha Toys Updated', $c1->fresh()->name);
    }

    public function test_customer_endpoints_reject_invalid_sessions_and_second_sales_login(): void
    {
        $this->getJson('/api/v1/customers')->assertStatus(401);

        User::factory()->sales()->create([
            'username' => 'sales_cust_session',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $login1 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_cust_session',
            'password' => 'SecretPass123!',
        ])->assertOk();
        $token1 = (string) $login1->json('data.token');

        // Login kedua ditolak selama perangkat pertama belum logout;
        // sesi pertama tetap bisa dipakai.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_cust_session',
            'password' => 'SecretPass123!',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->getJson('/api/v1/customers')
            ->assertOk();

        // Setelah logout, token lama ditolak dan login baru bisa.
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->getJson('/api/v1/customers')
            ->assertStatus(401);
    }
}
