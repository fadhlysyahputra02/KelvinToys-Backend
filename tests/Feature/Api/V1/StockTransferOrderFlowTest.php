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

 public function test_supplier_inbound_stock_recorded_only_on_warehouse_receipt_with_correction():void{
  $a=$this->product('SUP-1',10,5);$b=$this->product('SUP-2',0,0);
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/supplier-inbounds',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>50],['product_id'=>$b->id,'quantity_pieces'=>20]],'idempotency_key'=>'sup-1'])->assertCreated()->assertJsonPath('data.status','awaiting_receipt');
  $id=$r->json('data.id');$itemA=collect($r->json('data.items'))->firstWhere('product_id',$a->id);$itemB=collect($r->json('data.items'))->firstWhere('product_id',$b->id);
  $this->assertSame(5,$this->qty($a,$this->external));$this->assertSame(1,$this->notif($this->ag,'stock_transfer_order.supplier_inbound_created'));
  // replay idempoten
  $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/supplier-inbounds',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>50],['product_id'=>$b->id,'quantity_pieces'=>20]],'idempotency_key'=>'sup-1'])->assertCreated()->assertJsonPath('data.id',$id)->assertJsonPath('data.idempotent_replay',true);
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$itemA['id'],'quantity_pieces'=>48],['item_id'=>$itemB['id'],'quantity_pieces'=>20]]])->assertForbidden();
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$itemA['id'],'quantity_pieces'=>48,'discrepancy_note'=>'2 rusak'],['item_id'=>$itemB['id'],'quantity_pieces'=>20]]])->assertOk()->assertJsonPath('data.status','completed')->assertJsonPath('data.items.0.receipt_difference_pieces',-2);
  $this->assertSame(53,$this->qty($a,$this->external));$this->assertSame(10,$this->qty($a,$this->storeLoc));$this->assertSame(63,(int)$a->fresh()->sellable_stock);
  $this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.supplier_received'));
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$itemA['id'],'quantity_pieces'=>48],['item_id'=>$itemB['id'],'quantity_pieces'=>20]]])->assertStatus(422);
 }
 public function test_mutation_reserved_handover_no_deduction_receipt_moves_and_history():void{
  $a=$this->product('MUT-1',10,30);$b=$this->product('MUT-2',0,10);
  $this->as($this->agToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>1]]])->assertForbidden();
  $r=$this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations',['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$a->id,'quantity_pieces'=>12],['product_id'=>$b->id,'quantity_pieces'=>4]]])->assertCreated()->assertJsonPath('data.status','awaiting_handover');
  $id=$r->json('data.id');$ia=collect($r->json('data.items'))->firstWhere('product_id',$a->id);$ib=collect($r->json('data.items'))->firstWhere('product_id',$b->id);
  $this->assertSame(30,$this->qty($a,$this->external));
  $this->assertSame(12,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  // koreksi turun di bawah reservasi mutasi ditolak; koreksi sah memberi notifikasi
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>11])->assertStatus(422);
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/handover",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertOk()->assertJsonPath('data.status','awaiting_receipt');
  $this->assertSame(30,$this->qty($a,$this->external));$this->assertSame(1,$this->notif($this->admin,'stock_transfer_order.handed_over'));
  $this->as($this->agToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>11],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertForbidden();
  $this->as($this->adminToken)->postJson("/api/v1/stock-transfer-orders/{$id}/receive",['items'=>[['item_id'=>$ia['id'],'quantity_pieces'=>10],['item_id'=>$ib['id'],'quantity_pieces'=>4]]])->assertOk()->assertJsonPath('data.status','completed');
  $this->assertSame(20,$this->qty($a,$this->external));$this->assertSame(20,$this->qty($a,$this->storeLoc));$this->assertSame(40,(int)$a->fresh()->sellable_stock);
  $this->assertSame(0,(int)ProductStockLocation::withoutGlobalScopes()->where('product_id',$a->id)->where('stock_location_id',$this->external->id)->value('transfer_reserved_pieces'));
  $this->assertSame(1,$this->notif($this->ag,'stock_transfer_order.mutation_received'));
  foreach([$this->adminToken,$this->agToken] as $t)$this->as($t)->getJson('/api/v1/stock-transfer-orders?type=warehouse_to_store')->assertOk()->assertJsonCount(1,'data.items')->assertJsonPath('data.items.0.status','completed');
 }
 public function test_admin_gudang_correction_up_down_delete_notifies_store_unchanged_and_legacy_closed():void{
  $a=$this->product('COR-1',10,5);
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>9,'reason'=>'Hasil opname'])->assertOk();
  $this->assertSame(9,$this->qty($a,$this->external));$this->assertSame(10,$this->qty($a,$this->storeLoc));$this->assertSame(19,(int)$a->fresh()->sellable_stock);
  $this->as($this->agToken)->patchJson("/api/v1/admin-gudang/products/{$a->id}",['quantity_pieces'=>3,'reason'=>'Koreksi rusak'])->assertOk();
  $this->assertSame(13,(int)$a->fresh()->sellable_stock);$this->assertGreaterThanOrEqual(2,$this->notif($this->admin,'external_warehouse_stock.changed'));
  $this->assertTrue(StockMovement::withoutGlobalScopes()->where('product_id',$a->id)->where('movement_type','external_warehouse_correction')->exists());
  $this->as($this->agToken)->deleteJson("/api/v1/admin-gudang/products/{$a->id}")->assertOk()->assertJsonPath('data.returned_to_store_quantity_pieces',0);
  $this->assertSame(10,(int)$a->fresh()->sellable_stock);$this->assertSame(10,$this->qty($a,$this->storeLoc));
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
}
