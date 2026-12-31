<?php

namespace Tests\Feature\Api\V1;

use App\Models\AppNotification;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\QtyChangeApproval;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Persetujuan perubahan qty admin gudang: berapapun perubahan
 * wajib approve admin utama, stok belum berubah selama menunggu,
 * penolakan tidak mengubah stok, approve memeriksa ulang stok.
 */
class QtyChangeApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $admin;
    private User $ag;
    private string $adminToken;
    private string $agToken;
    private StockLocation $storeLoc;
    private StockLocation $external;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)
            ->create(['name' => 'Admin Utama', 'username' => 'admin_qty']);
        $this->adminToken = $this->admin->createToken('a')->plainTextToken;
        $items = $this->as($this->adminToken)->getJson('/api/v1/admin/stock-locations')
            ->assertOk()->json('data.items');
        $this->storeLoc = StockLocation::query()->findOrFail(collect($items)->firstWhere('type', 'store')['id']);
        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id, 'type' => 'external', 'name' => 'CC-02', 'is_active' => true,
        ]);
        $this->ag = User::factory()->adminGudang($this->external->id)->inStore($this->store)
            ->create(['name' => 'Admin Gudang', 'username' => 'ag_qty']);
        $this->agToken = $this->ag->createToken('ag')->plainTextToken;
    }

    private function as(string $t): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($t);
    }

    private function product(string $code, int $storeQty, int $extQty): Product
    {
        $p = new Product;
        $p->forceFill([
            'store_id' => $this->store->id, 'item_code' => $code, 'name' => 'Barang '.$code,
            'normalized_name' => Product::normalizeName('Barang '.$code), 'pieces_per_box' => 12,
            'selling_price_piece' => '10000', 'selling_price_box' => '110000', 'latest_cost_piece' => '6000',
            'sellable_stock' => $storeQty + $extQty, 'reserved_stock' => 0, 'unsellable_stock' => 0,
            'is_active' => true, 'version' => 1, 'inventory_revision' => 1, 'has_stock_history' => true,
        ])->save();
        foreach ([$this->storeLoc->id => $storeQty, $this->external->id => $extQty] as $loc => $q) {
            ProductStockLocation::withoutGlobalScopes()->create([
                'store_id' => $this->store->id, 'product_id' => $p->id, 'stock_location_id' => $loc,
                'quantity_pieces' => $q, 'reserved_pieces' => 0, 'transfer_reserved_pieces' => 0,
            ]);
        }

        return $p->refresh();
    }

    private function qty(Product $p, StockLocation $l): int
    {
        return (int) ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $p->id)->where('stock_location_id', $l->id)->value('quantity_pieces');
    }

    private function notif(User $u, string $type): int
    {
        return AppNotification::withoutGlobalScopes()->where('user_id', $u->id)->where('type', $type)->count();
    }

    public function test_correction_pending_duplicate_reject_and_notifications(): void
    {
        $a = $this->product('QAP-1', 10, 5);

        // Alasan wajib, qty sama tidak perlu pengajuan, qty 0 tetap dilarang.
        $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", ['quantity_pieces' => 9])
            ->assertStatus(422)->assertJsonPath('error.code', 'QTY_APPROVAL_REASON_REQUIRED');
        $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", [
            'quantity_pieces' => 5, 'reason' => 'Tidak berubah',
        ])->assertStatus(422)->assertJsonPath('error.code', 'QTY_UNCHANGED');
        $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", [
            'quantity_pieces' => 0, 'reason' => 'Kosongkan',
        ])->assertStatus(422)->assertJsonPath('error.code', 'ADMIN_GUDANG_QTY_ZERO_FORBIDDEN');

        $pending = $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", [
            'quantity_pieces' => 9, 'reason' => 'Hasil opname',
        ])->assertStatus(202)
            ->assertJsonPath('data.qty_approval.status', 'pending')
            ->assertJsonPath('data.qty_approval.quantity_before', 5)
            ->assertJsonPath('data.qty_approval.quantity_requested', 9)
            ->assertJsonPath('data.qty_approval.delta_pieces', 4);
        $approvalId = $pending->json('data.qty_approval.id');
        $this->assertSame(5, $this->qty($a, $this->external));
        $this->assertSame(1, $this->notif($this->admin, 'qty_approval.requested'));

        // Pending ganda item yang sama dicegah.
        $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", [
            'quantity_pieces' => 8, 'reason' => 'Opname ulang',
        ])->assertStatus(422)->assertJsonPath('error.code', 'QTY_APPROVAL_ALREADY_PENDING');

        // Admin gudang tidak bisa menyetujui; admin utama melihat daftar.
        $this->as($this->agToken)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/approve")->assertForbidden();
        $this->as($this->adminToken)->getJson('/api/v1/qty-approvals?status=pending')
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.requested_by.name', 'Admin Gudang')
            ->assertJsonPath('data.items.0.reason', 'Hasil opname');
        $this->as($this->agToken)->getJson('/api/v1/qty-approvals')
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.status', 'pending');

        // Tolak: stok tetap, admin gudang ternotifikasi, tidak bisa diproses lagi.
        $this->as($this->adminToken)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/reject", [
            'note' => 'Hitung ulang dulu',
        ])->assertOk()->assertJsonPath('data.qty_approval.status', 'rejected')
            ->assertJsonPath('data.qty_approval.review_note', 'Hitung ulang dulu');
        $this->assertSame(5, $this->qty($a, $this->external));
        $this->assertSame(15, (int) $a->fresh()->sellable_stock);
        $this->assertSame(1, $this->notif($this->ag, 'qty_approval.rejected'));
        $this->as($this->adminToken)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/approve")
            ->assertStatus(422)->assertJsonPath('error.code', 'QTY_APPROVAL_ALREADY_REVIEWED');
    }

    public function test_correction_approve_rechecks_current_qty_and_isolation(): void
    {
        $a = $this->product('QAP-2', 0, 5);
        $pending = $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", [
            'quantity_pieces' => 9, 'reason' => 'Hasil opname',
        ])->assertStatus(202);
        $approvalId = $pending->json('data.qty_approval.id');

        // Isolasi: admin toko lain tidak melihat/menyetujui pengajuan ini.
        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)
            ->create(['name' => 'Admin B', 'username' => 'admin_qty_b']);
        $tokenB = $adminB->createToken('b')->plainTextToken;
        $this->as($tokenB)->getJson('/api/v1/qty-approvals')->assertOk()->assertJsonCount(0, 'data.items');
        $this->as($tokenB)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/approve")->assertNotFound();

        // Qty berubah sejak diajukan: approve ditolak aman, tetap pending.
        ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $a->id)->where('stock_location_id', $this->external->id)
            ->update(['quantity_pieces' => 6]);
        $this->as($this->adminToken)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/approve")
            ->assertStatus(422)->assertJsonPath('error.code', 'QTY_CHANGED_SINCE_REQUEST');
        $this->assertSame('pending', QtyChangeApproval::withoutGlobalScopes()->find($approvalId)->status);
        $this->assertSame(6, $this->qty($a, $this->external));

        // Admin utama menolak, admin gudang mengajukan ulang qty terbaru.
        $this->as($this->adminToken)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/reject")->assertOk();
        $pending2 = $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}", [
            'quantity_pieces' => 9, 'reason' => 'Opname terbaru',
        ])->assertStatus(202)->assertJsonPath('data.qty_approval.quantity_before', 6);
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending2->json('data.qty_approval.id').'/approve')
            ->assertOk();
        $this->assertSame(9, $this->qty($a, $this->external));
        $this->assertSame(1, $this->notif($this->ag, 'qty_approval.approved'));
    }

    public function test_store_to_warehouse_exact_qty_no_approval_difference_reject_returns_to_receipt(): void
    {
        $a = $this->product('QAP-3', 50, 2);
        $r = $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse', [
            'warehouse_stock_location_id' => $this->external->id,
            'items' => [['product_id' => $a->id, 'quantity_pieces' => 50]],
        ])->assertCreated();
        $id = $r->json('data.id');
        $item = $r->json('data.items.0');

        // Selisih tanpa alasan ditolak; dengan alasan menunggu approve.
        $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 48]],
        ])->assertStatus(422)->assertJsonPath('error.code', 'QTY_APPROVAL_REASON_REQUIRED');
        $pending = $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 48]],
            'reason' => '2 pcs rusak di jalan',
        ])->assertStatus(202)->assertJsonPath('data.status', 'awaiting_qty_approval')
            ->assertJsonPath('data.pending_qty_approval.items.0.quantity_before', 50)
            ->assertJsonPath('data.pending_qty_approval.items.0.quantity_requested', 48)
            ->assertJsonPath('data.pending_qty_approval.items.0.delta_pieces', -2);
        $this->assertSame(2, $this->qty($a, $this->external));
        $this->assertSame(50, $this->qty($a, $this->storeLoc));

        // Checklist ulang saat menunggu approve tidak bisa (pending ganda).
        $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 50]],
        ])->assertStatus(422);

        // Tolak: kembali menunggu penerimaan, stok tidak bergerak.
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/reject', [
                'note' => 'Periksa ulang kiriman Store dulu',
            ])->assertOk()->assertJsonPath('data.transfer.status', 'awaiting_receipt');
        $this->assertSame(2, $this->qty($a, $this->external));
        $this->assertSame(50, $this->qty($a, $this->storeLoc));
        $this->assertSame(1, $this->notif($this->ag, 'qty_approval.rejected'));

        // Qty sama persis lanjut tanpa persetujuan.
        $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 50]],
        ])->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.approval_required', false);
        $this->assertSame(52, $this->qty($a, $this->external));
        $this->assertSame(0, $this->qty($a, $this->storeLoc));
    }

    public function test_handover_exact_no_approval_difference_reject_and_approve_recheck(): void
    {
        $a = $this->product('QAP-4', 0, 20);
        $r = $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations', [
            'warehouse_stock_location_id' => $this->external->id,
            'items' => [['product_id' => $a->id, 'quantity_pieces' => 10]],
        ])->assertCreated();
        $id = $r->json('data.id');
        $item = $r->json('data.items.0');

        // Selisih penyerahan menunggu approve; reservasi tetap rencana.
        $pending = $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 8]],
            'reason' => '2 pcs tidak layak kirim',
        ])->assertStatus(202)->assertJsonPath('data.status', 'awaiting_qty_approval');
        $this->assertSame(20, $this->qty($a, $this->external));
        $this->assertSame(10, (int) ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $a->id)->where('stock_location_id', $this->external->id)
            ->value('transfer_reserved_pieces'));
        // Penerimaan Store belum bisa sebelum approve.
        $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 8]],
        ])->assertStatus(422);

        // Stok fisik turun di bawah qty diajukan: approve gagal aman.
        ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $a->id)->where('stock_location_id', $this->external->id)
            ->update(['quantity_pieces' => 5]);
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/approve')
            ->assertStatus(422)->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK');
        $this->assertSame(5, $this->qty($a, $this->external));

        // Stok pulih: approve lanjut ke penerimaan Store.
        ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $a->id)->where('stock_location_id', $this->external->id)
            ->update(['quantity_pieces' => 20]);
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/approve')
            ->assertOk()->assertJsonPath('data.transfer.status', 'awaiting_receipt')
            ->assertJsonPath('data.transfer.items.0.handed_over_pieces', 8);
        $this->assertSame(20, $this->qty($a, $this->external));
        $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 8]],
        ])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame(12, $this->qty($a, $this->external));
        $this->assertSame(8, $this->qty($a, $this->storeLoc));

        // Penyerahan qty sama persis lanjut tanpa persetujuan.
        $r2 = $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations', [
            'warehouse_stock_location_id' => $this->external->id,
            'items' => [['product_id' => $a->id, 'quantity_pieces' => 5]],
        ])->assertCreated();
        $item2 = $r2->json('data.items.0');
        $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/'.$r2->json('data.id').'/handover', [
            'items' => [['item_id' => $item2['id'], 'quantity_pieces' => 5]],
        ])->assertOk()->assertJsonPath('data.status', 'awaiting_receipt')
            ->assertJsonPath('data.approval_required', false);
    }

    public function test_handover_difference_reject_returns_and_cancel_closes_pending(): void
    {
        $a = $this->product('QAP-5', 0, 20);
        $r = $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations', [
            'warehouse_stock_location_id' => $this->external->id,
            'items' => [['product_id' => $a->id, 'quantity_pieces' => 10]],
        ])->assertCreated();
        $id = $r->json('data.id');
        $item = $r->json('data.items.0');

        $pending = $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 9]],
            'reason' => 'Kurang 1 pcs',
        ])->assertStatus(202);
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/reject')
            ->assertOk()->assertJsonPath('data.transfer.status', 'awaiting_handover');
        $this->assertSame(20, $this->qty($a, $this->external));
        $this->assertSame(10, (int) ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $a->id)->where('stock_location_id', $this->external->id)
            ->value('transfer_reserved_pieces'));

        // Ajukan lagi lalu admin utama membatalkan transfer:
        // pengajuan ikut tertutup dan reservasi lepas.
        $pending2 = $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover", [
            'items' => [['item_id' => $item['id'], 'quantity_pieces' => 9]],
            'reason' => 'Tetap kurang 1 pcs',
        ])->assertStatus(202);
        $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $approval = QtyChangeApproval::withoutGlobalScopes()->find($pending2->json('data.qty_approval.id'));
        $this->assertSame('rejected', $approval->status);
        $this->assertNull($approval->pending_key);
        $this->assertSame(0, (int) ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $a->id)->where('stock_location_id', $this->external->id)
            ->value('transfer_reserved_pieces'));
        $this->assertSame(20, $this->qty($a, $this->external));
    }
}
