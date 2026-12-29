<?php

namespace Tests\Feature\Api\V1;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RealtimeConfigTest extends TestCase
{
    use RefreshDatabase;

    private const APP_KEY = 'reverb-app-key-server-saat-ini';

    private const APP_SECRET = 'reverb-app-secret-jangan-bocor';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();

        config([
            'broadcasting.connections.reverb.key' => self::APP_KEY,
            'broadcasting.connections.reverb.secret' => self::APP_SECRET,
            'reverb.apps.apps.0.key' => self::APP_KEY,
            'reverb.apps.apps.0.secret' => self::APP_SECRET,
        ]);
    }

    public function test_user_login_mendapat_reverb_app_key_dari_config_server(): void
    {
        $admin = User::factory()->administrator()->inStore($this->store)->create();
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/realtime-config')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reverb_app_key', self::APP_KEY);
    }

    public function test_semua_role_login_bisa_mengambil_realtime_config(): void
    {
        $users = [
            User::factory()->administrator()->inStore($this->store)->create(),
            User::factory()->sales()->inStore($this->store)->create(),
            User::factory()->adminGudang()->inStore($this->store)->create(),
        ];

        foreach ($users as $user) {
            $this->app['auth']->forgetGuards();

            $this->withToken($user->createToken('test')->plainTextToken)
                ->getJson('/api/v1/realtime-config')
                ->assertOk()
                ->assertJsonPath('data.reverb_app_key', self::APP_KEY);
        }
    }

    public function test_tamu_ditolak_401(): void
    {
        $this->getJson('/api/v1/realtime-config')
            ->assertUnauthorized();
    }

    public function test_secret_reverb_tidak_pernah_bocor_di_respons(): void
    {
        $admin = User::factory()->administrator()->inStore($this->store)->create();
        $token = $admin->createToken('test')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/realtime-config')
            ->assertOk();

        $this->assertStringNotContainsString(self::APP_SECRET, $response->getContent());
        $this->assertStringNotContainsString('secret', $response->getContent());
        $this->assertSame(['reverb_app_key'], array_keys($response->json('data')));
    }

    public function test_key_kosong_di_config_dikembalikan_null_bukan_error(): void
    {
        config([
            'broadcasting.connections.reverb.key' => null,
            'reverb.apps.apps.0.key' => null,
        ]);

        $admin = User::factory()->administrator()->inStore($this->store)->create();
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/realtime-config')
            ->assertOk()
            ->assertJsonPath('data.reverb_app_key', null);
    }
}
