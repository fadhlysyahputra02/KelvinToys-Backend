<?php

namespace Tests\Feature\Console;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetOperationalDataTest extends TestCase
{
    use RefreshDatabase;

    private function activeDatabaseName(): string
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            return (string) (DB::selectOne('SELECT DATABASE() as db')->db ?? '');
        }

        return (string) config("database.connections.{$driver}.database", $driver);
    }

    public function test_dry_run_and_wrong_database_confirmation_do_not_delete_data(): void
    {
        $user = User::factory()->administrator()->create();
        $product = Product::query()->create([
            'item_code' => 'RST-01',
            'name' => 'Produk Reset',
            'normalized_name' => 'produk reset',
            'pieces_per_box' => 6,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '55000.00',
            'is_active' => true,
            'version' => 1,
        ]);
        $product->forceFill(['sellable_stock' => 10, 'has_stock_history' => true])->save();

        Customer::query()->create([
            'name' => 'Customer Reset',
            'normalized_name' => 'customer reset',
            'is_active' => true,
            'version' => 1,
        ]);

        // Dry run keeps everything
        $this->artisan('app:reset-operational-data')
            ->expectsOutputToContain('MODE DRY-RUN')
            ->assertExitCode(0);

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(10, $product->fresh()->sellable_stock);

        // Wrong database name aborts
        $this->artisan('app:reset-operational-data', [
            '--execute' => true,
            '--confirm-database' => 'wrong_db_name',
        ])->assertExitCode(1);

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(1, User::query()->count());
    }

    public function test_execute_clears_operational_data_preserves_users_tokens_sessions_and_products(): void
    {
        $admin = User::factory()->administrator()->create();
        $token = $admin->createToken('android-keep')->plainTextToken;
        $this->assertNotEmpty($token);

        DB::table('sessions')->insert([
            'id' => 'sess-keep-1',
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'TestAgent',
            'payload' => base64_encode('data'),
            'last_activity' => time(),
        ]);

        $product = Product::query()->create([
            'item_code' => 'RST-02',
            'name' => 'Produk Dipertahankan',
            'normalized_name' => 'produk dipertahankan',
            'pieces_per_box' => 12,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '160000.00',
            'is_active' => true,
            'version' => 1,
        ]);
        $product->forceFill([
            'sellable_stock' => 25,
            'reserved_stock' => 5,
            'unsellable_stock' => 2,
            'return_pending_inspection_stock' => 1,
            'latest_cost_piece' => '9000.00',
            'has_stock_history' => true,
        ])->save();

        Customer::query()->create([
            'name' => 'Customer Hapus',
            'normalized_name' => 'customer hapus',
            'is_active' => true,
            'version' => 1,
        ]);

        Order::query()->create([
            'order_number' => 'ORD-RST-1',
            'owner_id' => $admin->id,
            'owner_name_snapshot' => $admin->name,
            'customer_type' => 'manual',
            'customer_name_snapshot' => 'Manual',
            'status' => Order::STATUS_DRAFT,
            'version' => 1,
            'hold_revision' => 1,
            'created_by' => $admin->id,
        ]);

        StockMovement::query()->create([
            'product_id' => $product->id,
            'stock_bucket' => StockMovement::BUCKET_SELLABLE,
            'movement_type' => 'initial_stock',
            'quantity_delta' => 25,
            'balance_before' => 0,
            'balance_after' => 25,
            'reference_type' => 'test',
            'reference_id' => 1,
            'actor_id' => $admin->id,
        ]);

        $dbName = $this->activeDatabaseName();

        // Keep customers & cost on SQLite/MySQL check
        $this->artisan('app:reset-operational-data', [
            '--execute' => true,
            '--confirm-database' => $dbName,
            '--keep-customers' => true,
            '--keep-cost' => true,
        ])->assertExitCode(0);

        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertSame(1, Product::query()->count());
        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, StockMovement::query()->count());

        $product->refresh();
        $this->assertSame(0, $product->sellable_stock);
        $this->assertSame(0, $product->reserved_stock);
        $this->assertSame(0, $product->unsellable_stock);
        $this->assertSame(0, (int) $product->return_pending_inspection_stock);
        $this->assertFalse((bool) $product->has_stock_history);
        $this->assertSame('9000.00', (string) $product->latest_cost_piece);
        $this->assertSame(0, Artisan::call('app:audit-inventory-invariants'));

        // Full reset without keep flags clears customers and latest_cost_piece too
        $this->artisan('app:reset-operational-data', [
            '--execute' => true,
            '--confirm-database' => $dbName,
        ])->assertExitCode(0);

        $this->assertSame(0, Customer::query()->count());
        $this->assertNull($product->fresh()->latest_cost_piece);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertSame(1, Product::query()->count());
    }
}
