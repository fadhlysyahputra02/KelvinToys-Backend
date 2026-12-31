<?php
namespace Tests\Feature\Api\V1;
use App\Models\AppNotification;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class StockTransferOrderFlowTest extends TestCase{
 use RefreshDatabase; private Store $store; private User $admin; private User $ag; private string $adminToken; private string $agToken; private StockLocation $storeLoc; private StockLocation $external;
 protected function setUp():void{parent::setUp();$this->store=Store::query()->orderBy('id')->firstOrFail();
  $this->admin=User::factory()->administrator()->inStore($this->store)->create(['name'=>'Admin Utama','username'=>'admin_transfer']);
  $this->adminToken=$this->admin->createToken('a')->plainTextToken;
  $items=$this->as($this->adminToken)->getJson('/api/v1/admin/stock-locations')->assertOk()->json('data.items');
  $this->storeLoc=StockLocation::query()->findOrFail(collect($items)->firstWhere('type','store')['id']);
  $this->external=StockLocation::withoutGlobalScopes()->create(['store_id'=>$this->store->id,'type'=>'external','name'=>'CC-02','is_active'=>true]);
  $this->ag=User::factory()->adminGudang($this->external->id)->inStore($this->store)->create(['name'=>'Admin Gudang','username'=>'ag_transfer']);
  $this->agToken=$this->ag->createToken('ag')->plainTextToken;}
 private function as(string $t):static{$this->app['auth']->forgetGuards();$this->defaultHeaders=[];$this->defaultCookies=[];$this->flushSession();return $this->withToken($t);}
 private function product(string $code,int $storeQty,int $extQty):Product{$p=new Product;$p->forceFill(['store_id'=>$this->store->id,'item_code'=>$code,'name'=>'Barang '.$code,'normalized_name'=>Product::normalizeName('Barang '.$code),'pieces_per_box'=>12,'selling_price_piece'=>'10000','selling_price_box'=>'110000','latest_cost_piece'=>'6000','sellable_stock'=>$storeQty+$extQty,'reserved_stock'=>0,'unsellable_stock'=>0,'is_active'=>true,'version'=>1,'inventory_revision'=>1,'has_stock_history'=>true])->save();
  foreach([$this->storeLoc->id=>$storeQty,$this->external->id=>$extQty] as $loc=>$q)ProductStockLocation::withoutGlobalScopes()->create(['store_id'=>$this->store->id,'product_id'=>$p->id,'stock_location_id'=>$loc,'quantity_pieces'=>$q,'reserved_pieces'=>0,'transfer_reserved_pieces'=>0]);return $p->refresh();}
 private function qty(Product $p,StockLocation $l):int{return (int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$p->id)->where('stock_location_id',$l->id)->value('quantity_pieces');}
 private function notif(User $u,string $type):int{return AppNotification::withoutGlobalScopes()->where('user_id',$u->id)->where('type',$type)->count();}
 private function approveQty($response):void{$approvalId=$response->json('data.qty_approval.id');$this->assertNotNull($approvalId);$this->as($this->adminToken)->postJson("/api/v1/admin/qty-approvals/{$approvalId}/approve")->assertOk()->assertJsonPath('data.qty_approval.status','approved');}

 public function test_store_to_warehouse_moves_only_on_warehouse_receipt_with_correction():void{
  // Satu pintu: barang ada di Store dulu, kirim ke gudang luar
  // mengurangi Store tepat sekali saat checklist penerimaan.
  $a=$this->product('SUP-1',60,5);$b=$this->product('SUP-2',20,0);
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>50],['product_id'=>$b->id,'quantity_pieces'=>20]],'idempotency_key'=>'sup-1'])->assertCreated()->assertJsonPath('data.status','awaiting_receipt')->assertJsonPath('data.from_stock_location_id',$this->storeLoc->id)->assertJsonPath('data.to_stock_location_id',$this->external->id);
  $id=$r->json('data.id');$itemA=collect($r->json('data.items'))->firstWhere('product_id',$a->id);$itemB=collect($r->json('data.items'))->firstWhere('product_id',$b->id);
  $this->assertSame(5,$this->qty($a,$this->external));$this->assertSame(60,$this->qty($a,$this->storeLoc));
  // Qty rencana ter-reservasi di Store sejak dibuat (anti oversell).
  $this->assertSame(50,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->storeLoc->id)->value('transfer_reserved_pieces'));
  $this->assertSame(1,$this->notif($this->ag,'stock_transfer_order.store_to_warehouse_created'));
  // replay idempoten (path lama tetap alias kompatibel, reservasi tidak dobel)
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/supplier-inbounds',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>50],['product_id'=>$b->id,'quantity_pieces'=>20]],'idempotency_key'=>'sup-1'])->assertCreated()->assertJsonPath('data.id',$id)->assertJsonPath('data.idempotent_replay',true);
  $this->assertSame(50,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->storeLoc->id)->value('transfer_reserved_pieces'));
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$itemA['id'],'quantity_pieces'=>48],['item_id'=>$itemB['id'],'quantity_pieces'=>20]]])->assertForbidden();
  // Selisih penerimaan wajib persetujuan admin utama: stok belum bergerak.
  $pending=$this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$itemA['id'],'quantity_pieces'=>48,'discrepancy_note'=>'2 rusak'],['item_id'=>$itemB['id'],'quantity_pieces'=>20]]])->assertStatus(202)->assertJsonPath('data.status','awaiting_qty_approval')->assertJsonPath('data.approval_required',true);
  $this->assertSame(5,$this->qty($a,$this->external));$this->assertSame(60,$this->qty($a,$this->storeLoc));
  $this->approveQty($pending);
  $done=$this->as($this->adminToken)->getJson("/api/v1/stock-transfer-orders/{$id}")->assertOk()->assertJsonPath('data.status','completed')->assertJsonPath('data.items.0.receipt_difference_pieces',-2);
  $this->assertStringContainsString('Kirim Store ke gudang luar',$done->json('data.narrative'));
  $this->assertStringNotContainsString('supplier',$done->json('data.narrative'));
  // Store berkurang dan gudang bertambah sejumlah qty disetujui;
  // total stok tidak berubah, reservasi lepas.
  $this->assertSame(53,$this->qty($a,$this->external));$this->assertSame(12,$this->qty($a,$this->storeLoc));$this->assertSame(65,(int)$a->fresh()->sellable_stock);
  $this->assertSame(20,$this->qty($b,$this->external));$this->assertSame(0,$this->qty($b,$this->storeLoc));
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->storeLoc->id)->value('transfer_reserved_pieces'));
  $this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.store_to_warehouse_received'));
  // Pergerakan tercatat sebagai pasangan transfer Store -> gudang.
  $this->assertSame(2,StockMovement::withoutGlobalScopes()->where('product_id',$a->id)->where('reference_type','stock_transfer_order')->where('reference_id',$id)->count());
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$itemA['id'],'quantity_pieces'=>48],['item_id'=>$itemB['id'],'quantity_pieces'=>20]]])->assertStatus(422);
 }
 public function test_mutation_reserved_handover_no_deduction_receipt_moves_and_history():void{
  $a=$this->product('MUT-1',10,30);$b=$this->product('MUT-2',0,10);
  // Admin gudang tetap tidak bisa membuat kiriman Store ke gudang luar.
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/supplier-inbounds',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertForbidden();
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders',['type'=>'supplier_inbound','warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertForbidden();
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>12],['product_id'=>$b->id,'quantity_pieces'=>4]]])->assertCreated()->assertJsonPath('data.status','awaiting_handover');
  $id=$r->json('data.id');$ia=collect($r->json('data.items'))->firstWhere('product_id',$a->id);$ib=collect($r->json('data.items'))->firstWhere('product_id',$b->id);
  $this->assertSame(30,$this->qty($a,$this->external));
  $this->assertSame(12,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  // koreksi turun di bawah reservasi mutasi ditolak; koreksi sah memberi notifikasi
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>11])->assertStatus(422);
  // Selisih penyerahan tanpa alasan ditolak; dengan alasan menunggu approve.
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertStatus(422)->assertJsonPath('error.code','QTY_APPROVAL_REASON_REQUIRED');
  $pending=$this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]],'reason'=>'1 pcs rusak'])->assertStatus(202)->assertJsonPath('data.status','awaiting_qty_approval');
  $this->assertSame(30,$this->qty($a,$this->external));
  $this->approveQty($pending);
  $this->as($this->adminToken)->getJson("/api/v1/stock-transfer-orders/{$id}")->assertOk()->assertJsonPath('data.status','awaiting_receipt');
  $this->assertSame(30,$this->qty($a,$this->external));$this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.handed_over'));
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertForbidden();
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>10],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertOk()->assertJsonPath('data.status','completed');
  $this->assertSame(20,$this->qty($a,$this->external));$this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(40,(int)$a->fresh()->sellable_stock);
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  $this->assertSame(1,$this->notif($this->ag,'stock_transfer_order.mutation_received'));
  foreach([$this->adminToken,$this->agToken] as $t)$this->as($t)->getJson('/api/v1/stock-transfer-orders?type=warehouse_to_store')->assertOk()->assertJsonCount(1,'data.items')->assertJsonPath('data.items.0.status','completed');
 }
 public function test_admin_gudang_correction_up_down_but_cannot_delete_row_or_zero_qty():void{
  $a=$this->product('COR-1',10,5);
  $pending=$this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>9,'reason'=>'Hasil opname'])->assertStatus(202)->assertJsonPath('data.approval_required',true);
  $this->assertSame(5,$this->qty($a,$this->external)); // stok belum berubah
  $this->approveQty($pending);
  $this->assertSame(9,$this->qty($a,$this->external));$this->assertSame(10,$this->qty($a,$this->storeLoc));$this->assertSame(19,(int)$a->fresh()->sellable_stock);
  $pending=$this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>3,'reason'=>'Koreksi rusak'])->assertStatus(202);
  $this->assertSame(9,$this->qty($a,$this->external));
  $this->approveQty($pending);
  $this->assertSame(13,(int)$a->fresh()->sellable_stock);$this->assertGreaterThanOrEqual(2,$this->notif($this->admin,'qty_approval.requested'));
  $this->assertTrue(StockMovement::withoutGlobalScopes()->where('product_id',$a->id)->where('movement_type','external_warehouse_correction')->exists());
  // Hapus baris ditutup 410 dan koreksi ke 0 ditolak 422: baris
  // dan qty tetap ada (bypass API langsung pun gagal).
  $this->as($this->agToken)->deleteJson("/api/v1/admin-gudang/products/{$a->id}")->assertStatus(410)->assertJsonPath('error.code','ADMIN_GUDANG_DELETE_ROW_FORBIDDEN');
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>0])->assertStatus(422)->assertJsonPath('error.code','ADMIN_GUDANG_QTY_ZERO_FORBIDDEN');
  $this->assertSame(3,$this->qty($a,$this->external));$this->assertSame(13,(int)$a->fresh()->sellable_stock);$this->assertSame(10,$this->qty($a,$this->storeLoc));
  // Turun sampai minimal 1 boleh; ke 0 tetap tidak.
  $pending=$this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>1,'reason'=>'Sisa 1 pcs'])->assertStatus(202);
  $this->approveQty($pending);
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>0])->assertStatus(422)->assertJsonPath('error.code','ADMIN_GUDANG_QTY_ZERO_FORBIDDEN');
  $this->assertSame(1,$this->qty($a,$this->external));
  // Baris existing qty 0 boleh dinaikkan (target 0 tetap ditolak).
  $c=$this->product('COR-0',0,0);
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$c->id}",['quantity_pieces'=>0])->assertStatus(422)->assertJsonPath('error.code','ADMIN_GUDANG_QTY_ZERO_FORBIDDEN');
  $pending=$this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$c->id}",['quantity_pieces'=>4,'reason'=>'Ditemukan 4 pcs'])->assertStatus(202);
  $this->approveQty($pending);
  $this->assertSame(4,$this->qty($c,$this->external));
  $this->as($this->agToken)->deleteJson("/api/v1/admin-gudang/products/{$c->id}")->assertStatus(410)->assertJsonPath('error.code','ADMIN_GUDANG_DELETE_ROW_FORBIDDEN');
  $this->assertSame(4,$this->qty($c,$this->external));
  $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers',['product_id'=>$a->id,'to_stock_location_id'=>$this->external->id,'quantity_pieces'=>1,'reason'=>'lama'])->assertStatus(410)->assertJsonPath('error.code','TRANSFER_FLOW_CHANGED');
  $this->as($this->agToken)->postJson('/api/v1/warehouse-transfer-requests',['product_id'=>$a->id,'quantity_pieces'=>1])->assertStatus(410);
 }
 public function test_mutation_cannot_exceed_available_and_cancel_releases_reservation():void{
  $a=$this->product('MUT-9',0,5);
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>6]]])->assertStatus(422);
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>5]]])->assertCreated();
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertStatus(422);
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/'.$r->json('data.id').'/cancel')->assertOk()->assertJsonPath('data.status','cancelled');
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
 }

 public function test_admin_gudang_creates_multi_item_mutation_only_from_own_warehouse_full_flow():void{
  $a=$this->product('AGM-1',10,30);$b=$this->product('AGM-2',0,10);$noStock=$this->product('AGM-3',5,0);
  $otherExternal=StockLocation::withoutGlobalScopes()->create(['store_id'=>$this->store->id,'type'=>'external','name'=>'CC-99','is_active'=>true]);
  $otherAg=User::factory()->adminGudang($otherExternal->id)->inStore($this->store)->create(['name'=>'Admin Gudang Lain','username'=>'ag_lain']);
  $otherAgToken=$otherAg->createToken('ag2')->plainTextToken;
  $storeB=Store::query()->create(['name'=>'Toko B','is_active'=>true]);
  $externalB=StockLocation::withoutGlobalScopes()->create(['store_id'=>$storeB->id,'type'=>'external','name'=>'CC-B','is_active'=>true]);
  // Gudang lain satu toko, gudang toko lain, item tanpa stok tersedia
  // di gudangnya, dan qty melebihi tersedia: semua ditolak.
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$otherExternal->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertForbidden()->assertJsonPath('error.code','ADMIN_GUDANG_WAREHOUSE_FORBIDDEN');
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$externalB->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertForbidden()->assertJsonPath('error.code','ADMIN_GUDANG_WAREHOUSE_FORBIDDEN');
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$noStock->id,'quantity_pieces'=>1]]])->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK');
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>31]]])->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK');
  // Buat multi-item dari gudang tugasnya (gudang asal boleh kosong,
  // server memakai ikatan admin gudang) -> admin utama ternotifikasi,
  // qty ter-reservasi anti oversell, stok fisik belum bergerak.
  $r=$this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['items'=>[['product_id'=>$a->id,'quantity_pieces'=>12],['product_id'=>$b->id,'quantity_pieces'=>4]]])->assertCreated()->assertJsonPath('data.type','warehouse_to_store')->assertJsonPath('data.status','awaiting_handover')->assertJsonPath('data.from_stock_location_id',$this->external->id)->assertJsonPath('data.created_by.id',$this->ag->id);
  $id=$r->json('data.id');$ia=collect($r->json('data.items'))->firstWhere('product_id',$a->id);$ib=collect($r->json('data.items'))->firstWhere('product_id',$b->id);
  $this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.mutation_requested'));
  $this->assertSame(30,$this->qty($a,$this->external));$this->assertSame(10,$this->qty($a,$this->storeLoc));
  $this->assertSame(12,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  // Reservasi menahan mutasi lain yang akan oversell.
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>19]]])->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK');
  // Admin gudang gudang lain tidak melihat dan tidak bisa handover.
  $this->as($otherAgToken)->getJson("/api/v1/stock-transfer-orders/{$id}")->assertNotFound();
  $this->as($otherAgToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>12],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertNotFound();
  $this->as($otherAgToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")->assertNotFound();
  // Checklist penyerahan admin gudang pembuat: stok belum bergerak,
  // admin utama ternotifikasi; sesudah itu pembuat tidak bisa batal.
  $pending=$this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]],'reason'=>'1 pcs kurang'])->assertStatus(202)->assertJsonPath('data.status','awaiting_qty_approval');
  $this->approveQty($pending);
  $this->as($this->adminToken)->getJson("/api/v1/stock-transfer-orders/{$id}")->assertOk()->assertJsonPath('data.status','awaiting_receipt')->assertJsonPath('data.handed_over_by.id',$this->ag->id);
  $this->assertSame(30,$this->qty($a,$this->external));$this->assertSame(10,$this->qty($a,$this->storeLoc));
  $this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.handed_over'));
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")->assertStatus(422)->assertJsonPath('error.code','INVALID_TRANSFER_STATUS');
  // Admin gudang tidak bisa submit penerimaan Store; admin utama
  // menerima -> stok bergerak tepat sekali, admin gudang ternotifikasi.
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertForbidden();
  $done=$this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertOk()->assertJsonPath('data.status','completed')->assertJsonPath('data.received_by.id',$this->admin->id);
  $this->assertSame(19,$this->qty($a,$this->external));$this->assertSame(21,$this->qty($a,$this->storeLoc));$this->assertSame(40,(int)$a->fresh()->sellable_stock);
  $this->assertSame(6,$this->qty($b,$this->external));$this->assertSame(4,$this->qty($b,$this->storeLoc));
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  $this->assertSame(1,$this->notif($this->ag,'stock_transfer_order.mutation_received'));
  $this->assertStringContainsString('Dibuat oleh Admin Gudang',$done->json('data.narrative'));
  $this->assertStringContainsString('diserahkan oleh Admin Gudang',$done->json('data.narrative'));
  $this->assertStringContainsString('diterima oleh Admin Utama',$done->json('data.narrative'));
  // Submit ulang tidak menggerakkan stok lagi; selesai tidak bisa batal.
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertStatus(422);
  $this->assertSame(19,$this->qty($a,$this->external));$this->assertSame(21,$this->qty($a,$this->storeLoc));
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")->assertStatus(422);
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")->assertStatus(422);
 }
 public function test_mutation_cancel_rules_creator_admin_and_notifications():void{
  $a=$this->product('AGC-1',0,20);
  // Pembuat admin gudang batal sebelum penyerahan: reservasi lepas,
  // admin utama ternotifikasi, pelaku tercatat.
  $r=$this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders',['type'=>'warehouse_to_store','warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>5]]])->assertCreated();
  $id=$r->json('data.id');
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status','cancelled')->assertJsonPath('data.cancelled_by.id',$this->ag->id);
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  $this->assertSame(20,$this->qty($a,$this->external));
  $this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.cancelled'));
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/cancel")->assertStatus(422);
  // Mutasi buatan admin utama: admin gudang (bukan pembuat) tidak
  // bisa batal walau sebelum penyerahan; admin utama bisa batal
  // sesudah penyerahan sebelum selesai, admin gudang ternotifikasi.
  $r2=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>6]]])->assertCreated();
  $id2=$r2->json('data.id');$item2=$r2->json('data.items.0');
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id2}/cancel")->assertForbidden();
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id2}/handover",['items'=>[['item_id'=>$item2['id'],'quantity_pieces'=>6]]])->assertOk();
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id2}/cancel")->assertOk()->assertJsonPath('data.status','cancelled')->assertJsonPath('data.cancelled_by.id',$this->admin->id);
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  $this->assertSame(20,$this->qty($a,$this->external));$this->assertSame(0,$this->qty($a,$this->storeLoc));
  $this->assertSame(1,$this->notif($this->ag,'stock_transfer_order.cancelled'));
 }

 public function test_store_to_warehouse_limited_by_store_stock_and_mutation_by_warehouse_stock():void{
  // Kirim ke Gudang Luar dibatasi stok Store tersedia: melebihi
  // ditolak 422 jelas, tepat sebesar tersedia boleh dan
  // ter-reservasi sehingga kiriman berikutnya tidak oversell.
  $a=$this->product('SUP-BIG',1000,2);
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1001]]])->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK')->assertJsonPath('error.details.available_pieces',1000)->assertJsonPath('error.details.requested_pieces',1001);
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1000]]])->assertCreated()->assertJsonPath('data.status','awaiting_receipt');
  $item=$r->json('data.items.0');
  $this->assertSame(2,$this->qty($a,$this->external));$this->assertSame(1000,$this->qty($a,$this->storeLoc));
  // Reservasi menahan kiriman lain selama pending.
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertStatus(422)->assertJsonPath('error.details.available_pieces',0);
  $pending=$this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/'.$r->json('data.id').'/receive',['items'=>[['item_id'=>$item['id'],'quantity_pieces'=>999]],'reason'=>'Kurang 1 pcs'])->assertStatus(202)->assertJsonPath('data.status','awaiting_qty_approval');
  $this->assertSame(2,$this->qty($a,$this->external));$this->assertSame(1000,$this->qty($a,$this->storeLoc));
  $this->approveQty($pending);
  $this->as($this->adminToken)->getJson('/api/v1/stock-transfer-orders/'.$r->json('data.id'))->assertOk()->assertJsonPath('data.status','completed');
  $this->assertSame(1001,$this->qty($a,$this->external));$this->assertSame(1,$this->qty($a,$this->storeLoc));
  // Sebaliknya Mutasi ke Store tetap dibatasi stok tersedia gudang
  // asal (validasi frontend saat mengetik hanya bantuan; backend
  // menolak melebihi tersedia untuk admin utama maupun admin gudang).
  $b=$this->product('MUT-LIM',50,3);
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$b->id,'quantity_pieces'=>4]]])->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK')->assertJsonPath('error.details.available_pieces',3);
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$b->id,'quantity_pieces'=>4]]])->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK')->assertJsonPath('error.details.available_pieces',3);
  // Tepat sebesar tersedia boleh, lalu reservasi menahan sisanya.
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$b->id,'quantity_pieces'=>3]]])->assertCreated();
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$b->id,'quantity_pieces'=>1]]])->assertStatus(422)->assertJsonPath('error.details.available_pieces',0);
 }

 public function test_store_to_warehouse_exact_receive_reject_approval_and_cancel_release():void{
  $a=$this->product('STW-1',30,4);
  // Qty sama: langsung bergerak Store -> gudang, tepat sekali.
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>10]]])->assertCreated();
  $item=$r->json('data.items.0');
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/'.$r->json('data.id').'/receive',['items'=>[['item_id'=>$item['id'],'quantity_pieces'=>10]]])->assertOk()->assertJsonPath('data.status','completed');
  $this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(14,$this->qty($a,$this->external));$this->assertSame(34,(int)$a->fresh()->sellable_stock);
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/'.$r->json('data.id').'/receive',['items'=>[['item_id'=>$item['id'],'quantity_pieces'=>10]]])->assertStatus(422);
  $this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(14,$this->qty($a,$this->external));
  // Selisih ditolak admin utama: stok tidak bergerak, reservasi
  // rencana tetap menahan, lalu batal melepas reservasi.
  $r2=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>8]]])->assertCreated();
  $item2=$r2->json('data.items.0');
  $pending=$this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/'.$r2->json('data.id').'/receive',['items'=>[['item_id'=>$item2['id'],'quantity_pieces'=>9]],'reason'=>'Terhitung 9 pcs'])->assertStatus(202);
  $this->as($this->adminToken)->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/reject',['note'=>'Hitung ulang'])->assertOk()->assertJsonPath('data.transfer.status','awaiting_receipt');
  $this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(14,$this->qty($a,$this->external));
  $this->assertSame(8,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->storeLoc->id)->value('transfer_reserved_pieces'));
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/'.$r2->json('data.id').'/cancel')->assertOk()->assertJsonPath('data.status','cancelled');
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->storeLoc->id)->value('transfer_reserved_pieces'));
  $this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(14,$this->qty($a,$this->external));
  // Selisih lebih yang disetujui tetap tidak boleh melebihi stok
  // Store tersedia + reservasi sendiri: approve gagal aman 422.
  $r3=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/store-to-warehouse',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>20]]])->assertCreated();
  $item3=$r3->json('data.items.0');
  $pending3=$this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/'.$r3->json('data.id').'/receive',['items'=>[['item_id'=>$item3['id'],'quantity_pieces'=>21]],'reason'=>'Terhitung 21 pcs'])->assertStatus(202);
  $this->as($this->adminToken)->postJson('/api/v1/admin/qty-approvals/'.$pending3->json('data.qty_approval.id').'/approve')->assertStatus(422)->assertJsonPath('error.code','INSUFFICIENT_AVAILABLE_STOCK');
  $this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(14,$this->qty($a,$this->external));
 }

}
