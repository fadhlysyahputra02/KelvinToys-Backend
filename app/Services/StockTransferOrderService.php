<?php
namespace App\Services;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\QtyChangeApproval;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransferOrder;
use App\Models\User;
use App\Support\InventoryBroadcaster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alur transfer gudang luar (aturan satu pintu): semua barang masuk
 * Store dulu. "Kirim ke Gudang Luar" (type lama supplier_inbound,
 * nilai DB dipertahankan agar data pending lama tetap terbaca)
 * adalah pindahan Store -> gudang luar: admin utama membuat kiriman
 * multi-item, qty rencana ter-reservasi di Store sejak dibuat
 * (transfer_reserved_pieces, pola sama dengan mutasi gudang->Store)
 * agar Store tidak oversell, dan stok baru bergerak tepat sekali
 * saat admin gudang checklist penerimaan: Store berkurang dan
 * gudang luar bertambah sejumlah qty diterima yang disetujui.
 * Selisih qty berapapun menunggu Persetujuan Qty admin utama;
 * ditolak = stok tidak bergerak dan reservasi tetap menahan qty
 * rencana sampai checklist ulang/batal. Mutasi gudang->Store:
 * checklist serah admin gudang tanpa stok bergerak, stok bergerak
 * tepat sekali saat admin utama checklist terima di Store.
 */
class StockTransferOrderService {
 public function __construct(private readonly StockLocationService $locations, private readonly AppNotificationService $notifications) {}

 public function create(User $actor,string $type,int $warehouseId,array $items,?string $note,?string $idem,?string $ip=null,?string $ua=null):array{
  $items=collect($items)->map(fn($i)=>['product_id'=>(int)$i['product_id'],'quantity_pieces'=>(int)$i['quantity_pieces']])->sortBy('product_id')->values()->all();
  $hash=hash('sha256',json_encode([$type,$warehouseId,$items,$note]));
  return DB::transaction(function()use($actor,$type,$warehouseId,$items,$note,$idem,$hash,$ip,$ua){
   if($type===StockTransferOrder::TYPE_SUPPLIER_INBOUND&&!$actor->isAdministrator())return $this->error('FORBIDDEN','Hanya admin utama yang bisa mengirim barang dari Store ke gudang luar.',403);
   if($type===StockTransferOrder::TYPE_WAREHOUSE_TO_STORE&&!$actor->isAdministrator()){
    if(!$actor->isAdminGudang())return $this->error('FORBIDDEN','Hanya admin utama atau admin gudang gudang asal yang bisa membuat mutasi ke Store.',403);
    if($actor->stock_location_id===null)return $this->error('ADMIN_GUDANG_LOCATION_REQUIRED','Akun admin gudang belum terikat gudang luar aktif. Hubungi admin utama toko.',403);
    if((int)$actor->stock_location_id!==$warehouseId)return $this->error('ADMIN_GUDANG_WAREHOUSE_FORBIDDEN','Admin gudang hanya bisa membuat mutasi dari gudang tugasnya sendiri.',403,['warehouse_stock_location_id'=>$warehouseId]);
   }
   if($idem){$old=StockTransferOrder::withoutGlobalScopes()->where('created_by',$actor->id)->where('idempotency_key',$idem)->lockForUpdate()->first();
    if($old){return $old->payload_hash===$hash?['order'=>$this->load($old),'idempotent_replay'=>true]:$this->error('IDEMPOTENCY_CONFLICT','Idempotency key sudah digunakan dengan payload berbeda.',409);}}
   $warehouse=StockLocation::withoutGlobalScopes()->where('store_id',$actor->store_id)->where('type',StockLocation::TYPE_EXTERNAL)->where('is_active',true)->lockForUpdate()->find($warehouseId);
   if(!$warehouse)return $this->error('STOCK_LOCATION_INVALID','Gudang luar tidak ditemukan, bukan milik toko ini, atau nonaktif.',422);
   $storeLoc=$this->locations->ensureStoreLocation((int)$actor->store_id);
   $products=[];
   foreach($items as $item){
    $p=Product::query()->lockForUpdate()->find($item['product_id']);
    if(!$p)return $this->error('NOT_FOUND','Barang tidak ditemukan.',404,['product_id'=>$item['product_id']]);
    if(!$p->is_active)return $this->error('PRODUCT_INACTIVE','Barang nonaktif tidak bisa ditransfer.',422,['product_id'=>(int)$p->id]);
    $this->locations->ensureProductRows($p); $products[]=$p;
    // Kedua arah dibatasi stok tersedia lokasi asal: kirim ke
    // gudang luar dari Store, mutasi ke Store dari gudang luar.
    $sourceLoc=$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?$storeLoc:$warehouse;
    $entry=collect($this->locations->availabilityByLocation($p))->firstWhere('location.id',(int)$sourceLoc->id);
    if($item['quantity_pieces']>(int)($entry['available_pieces']??0))return $this->error('INSUFFICIENT_AVAILABLE_STOCK',$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?'Qty kirim melebihi stok Store tersedia (fisik dikurangi reservasi pesanan, hold, dan kiriman lain). Barang masuk Store dulu sebelum dikirim ke gudang luar.':'Qty mutasi melebihi stok tersedia gudang luar (fisik dikurangi reservasi pesanan, hold, dan mutasi lain).',422,['product_id'=>(int)$p->id,'available_pieces'=>(int)($entry['available_pieces']??0),'requested_pieces'=>$item['quantity_pieces'],'source_stock_location_id'=>(int)$sourceLoc->id]);
   }
   $order=StockTransferOrder::withoutGlobalScopes()->create(['store_id'=>(int)$actor->store_id,'type'=>$type,
    'status'=>$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?StockTransferOrder::STATUS_AWAITING_RECEIPT:StockTransferOrder::STATUS_AWAITING_HANDOVER,
    'from_stock_location_id'=>$type===StockTransferOrder::TYPE_WAREHOUSE_TO_STORE?(int)$warehouse->id:(int)$storeLoc->id,
    'to_stock_location_id'=>$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?(int)$warehouse->id:(int)$storeLoc->id,
    'created_by'=>(int)$actor->id,'note'=>$note,'idempotency_key'=>$idem?:null,'payload_hash'=>$hash]);
   foreach($items as $idx=>$item){$p=$products[$idx];
    $order->items()->create(['product_id'=>(int)$p->id,'item_code_snapshot'=>$p->item_code,'product_name_snapshot'=>$p->name,'planned_pieces'=>$item['quantity_pieces']]);
    $reserveLoc=$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?$storeLoc:$warehouse;
    $row=$this->row($p,$reserveLoc);$row->transfer_reserved_pieces=(int)$row->transfer_reserved_pieces+$item['quantity_pieces'];$row->save();
   }
   $this->audit($actor,$order,'stock_transfer_order.created',['type'=>$type,'items'=>$items],$ip,$ua);
   $summary=$this->summary($order->fresh('items'));
   if($type===StockTransferOrder::TYPE_WAREHOUSE_TO_STORE&&$actor->isAdminGudang()&&!$actor->isAdministrator()){
    // Pembuat admin gudang: pihak lawan yang dinotifikasi admin utama.
    $this->notifications->notifyAdmins((int)$actor->store_id,(int)$actor->id,'stock_transfer_order.mutation_requested','Mutasi ke Store dibuat admin gudang',"{$actor->name} membuat mutasi #{$order->id} dari {$warehouse->label()} ke Store: {$summary}. Qty ter-reservasi; stok gudang baru berkurang setelah checklist penyerahan admin gudang Anda terima di Store.",'stock_transfer_order',(int)$order->id,'/riwayat-transfer/'.$order->id,'stock_transfer_order:'.$order->id.':created');
   }else{
    $this->notifications->notifyChecklistLocationUsers(storeId:(int)$actor->store_id,exceptUserId:(int)$actor->id,
     type:$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?'stock_transfer_order.store_to_warehouse_created':'stock_transfer_order.mutation_requested',
     title:$type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?'Barang Store menuju gudang luar':'Permintaan mutasi ke Store',
     body:($type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?"{$actor->name} mengirim barang dari Store ke {$warehouse->label()}: {$summary}. Qty ter-reservasi di Store; stok Store baru berkurang dan gudang bertambah setelah Anda menerima dan menchecklist qty yang sampai.":"{$actor->name} meminta mutasi dari {$warehouse->label()} ke Store: {$summary}. Checklist penyerahan belum mengurangi stok gudang."),
     targetType:'stock_transfer_order',targetId:(int)$order->id,targetPath:'/riwayat-transfer/'.$order->id,
     dedupeKey:'stock_transfer_order:'.$order->id.':created',locationIds:[(int)$warehouse->id]);
   }
   return ['order'=>$this->load($order),'idempotent_replay'=>false];
  },3);
 }

 public function handover(User $actor,int $id,array $items,?string $note=null,?string $reason=null):array{
  return DB::transaction(function()use($actor,$id,$items,$note,$reason){
   $order=$this->lockVisible($actor,$id); if(!$order)return $this->error('NOT_FOUND','Transfer tidak ditemukan.',404);
   if($order->type!==StockTransferOrder::TYPE_WAREHOUSE_TO_STORE||$order->status!==StockTransferOrder::STATUS_AWAITING_HANDOVER)return $this->error('INVALID_TRANSFER_STATUS','Transfer ini tidak sedang menunggu penyerahan admin gudang.',422,['status'=>$order->status]);
   if(!$actor->isAdminGudang()||(int)$actor->stock_location_id!==(int)$order->from_stock_location_id)return $this->error('FORBIDDEN','Hanya admin gudang gudang asal yang bisa checklist penyerahan.',403);
   $map=collect($items)->keyBy(fn($i)=>(int)$i['item_id']);
   if($map->count()!==$order->items->count()||$order->items->contains(fn($i)=>!$map->has((int)$i->id)))return $this->error('CHECKLIST_ITEMS_MISMATCH','Checklist harus memuat semua item transfer tepat sekali.',422);
   // Selisih qty penyerahan dari rencana wajib persetujuan admin
   // utama: berhenti di sini, stok/reservasi belum berubah.
   $hasDifference=$order->items->contains(fn($i)=>(int)$map[(int)$i->id]['quantity_pieces']!==(int)$i->planned_pieces);
   if($hasDifference){
    $approvalReason=$this->approvalReason($order,$map,$reason);
    if($approvalReason===null)return $this->error('QTY_APPROVAL_REASON_REQUIRED','Qty diserahkan berbeda dari rencana. Alasan selisih wajib diisi singkat, lalu pengajuan menunggu persetujuan Admin Utama dan stok belum berubah.',422);
    $invalid=$this->validateHandoverAvailability($order,$map);
    if($invalid!==null)return $invalid;
    return $this->requestQtyApproval($actor,$order,QtyChangeApproval::TYPE_MUTATION_HANDOVER,$order->fromStockLocation,$map,$approvalReason);
   }
   return $this->applyHandover($actor,$order,$map,$note,(int)$actor->id);
  },3);
 }

 public function receive(User $actor,int $id,array $items,?string $note=null,?string $reason=null):array{
  return DB::transaction(function()use($actor,$id,$items,$note,$reason){
   $order=$this->lockVisible($actor,$id); if(!$order)return $this->error('NOT_FOUND','Transfer tidak ditemukan.',404);
   if($order->status!==StockTransferOrder::STATUS_AWAITING_RECEIPT)return $this->error('INVALID_TRANSFER_STATUS','Transfer ini tidak sedang menunggu penerimaan.',422,['status'=>$order->status]);
   $supplier=$order->type===StockTransferOrder::TYPE_SUPPLIER_INBOUND;
   if($supplier&&(!$actor->isAdminGudang()||(int)$actor->stock_location_id!==(int)$order->to_stock_location_id))return $this->error('FORBIDDEN','Hanya admin gudang gudang tujuan yang bisa menerima kiriman dari Store.',403);
   if(!$supplier&&!$actor->isAdministrator())return $this->error('FORBIDDEN','Hanya admin utama yang bisa submit penerimaan mutasi di Store.',403);
   $map=collect($items)->keyBy(fn($i)=>(int)$i['item_id']);
   if($map->count()!==$order->items->count()||$order->items->contains(fn($i)=>!$map->has((int)$i->id)))return $this->error('CHECKLIST_ITEMS_MISMATCH','Checklist harus memuat semua item transfer tepat sekali.',422);
   // Selisih qty penerimaan gudang luar dari rencana wajib
   // persetujuan admin utama: stok belum bergerak. Penerimaan
   // mutasi oleh admin utama sendiri tidak perlu persetujuan.
   if($supplier){
    $hasDifference=$order->items->contains(fn($i)=>(int)$map[(int)$i->id]['quantity_pieces']!==(int)$i->planned_pieces);
    if($hasDifference){
     $approvalReason=$this->approvalReason($order,$map,$reason);
     if($approvalReason===null)return $this->error('QTY_APPROVAL_REASON_REQUIRED','Qty diterima berbeda dari rencana kiriman. Alasan selisih wajib diisi singkat, lalu pengajuan menunggu persetujuan Admin Utama dan stok belum bergerak.',422);
     return $this->requestQtyApproval($actor,$order,QtyChangeApproval::TYPE_SUPPLIER_RECEIPT,$order->toStockLocation,$map,$approvalReason);
    }
   }
   return $this->applyReceive($actor,$order,$map,$note,(int)$actor->id);
  },3);
 }

 /**
  * Terapkan checklist selisih yang sudah disetujui admin utama.
  * Dipanggil QtyApprovalService di dalam transaksinya; stok/
  * reservasi diperiksa ulang di sini sebelum bergerak tepat sekali.
  */
 public function executeApprovedChecklist(QtyChangeApproval $approval,User $approver):array{
  $order=StockTransferOrder::withoutGlobalScopes()->where('store_id',$approver->store_id)
   ->with(['items','fromStockLocation','toStockLocation','creator','handedOverBy','receivedBy','cancelledBy','pendingQtyApproval.requester','pendingQtyApproval.stockLocation'])
   ->lockForUpdate()->find($approval->stock_transfer_order_id);
  if(!$order)return $this->error('NOT_FOUND','Transfer pengajuan tidak ditemukan.',404);
  if($order->status!==StockTransferOrder::STATUS_AWAITING_QTY_APPROVAL)return $this->error('INVALID_TRANSFER_STATUS','Transfer ini tidak sedang menunggu persetujuan qty.',422,['status'=>$order->status]);
  $requester=User::query()->find($approval->requested_by);
  if(!$requester)return $this->error('NOT_FOUND','Admin gudang pengaju tidak ditemukan.',404);
  $map=collect($approval->items??[])->map(fn($i)=>[
   'item_id'=>(int)($i['item_id']??0),
   'quantity_pieces'=>(int)($i['quantity_requested']??0),
   'discrepancy_note'=>$i['discrepancy_note']??$approval->reason,
  ])->keyBy('item_id');
  if($map->count()!==$order->items->count()||$order->items->contains(fn($i)=>!$map->has((int)$i->id)))return $this->error('CHECKLIST_ITEMS_MISMATCH','Item pengajuan tidak cocok dengan item transfer.',422);
  if($approval->type===QtyChangeApproval::TYPE_MUTATION_HANDOVER){
   return $this->applyHandover($requester,$order,$map,null,(int)$requester->id);
  }
  return $this->applyReceive($requester,$order,$map,null,(int)$requester->id);
 }

 private function approvalReason(StockTransferOrder $order,$map,?string $reason):?string{
  if($reason!==null&&trim($reason)!=='')return trim($reason);
  $notes=$order->items
   ->filter(fn($i)=>(int)$map[(int)$i->id]['quantity_pieces']!==(int)$i->planned_pieces)
   ->map(fn($i)=>trim((string)($map[(int)$i->id]['discrepancy_note']??'')))
   ->filter()->unique()->values();
  return $notes->isEmpty()?null:$notes->implode('; ');
 }

 private function requestQtyApproval(User $actor,StockTransferOrder $order,string $type,StockLocation $warehouse,$map,string $reason):array{
  $pendingKey='transfer:'.$order->id;
  if(QtyChangeApproval::withoutGlobalScopes()->where('pending_key',$pendingKey)->exists()){
   return $this->error('QTY_APPROVAL_ALREADY_PENDING','Sudah ada pengajuan perubahan qty transfer ini yang menunggu persetujuan Admin Utama. Stok belum berubah; tunggu keputusan Admin Utama dulu.',422);
  }
  $lines=$order->items->map(fn($i)=>[
   'item_id'=>(int)$i->id,'product_id'=>$i->product_id!==null?(int)$i->product_id:null,
   'product_code'=>$i->item_code_snapshot,'product_name'=>$i->product_name_snapshot,
   'quantity_before'=>(int)$i->planned_pieces,
   'quantity_requested'=>(int)$map[(int)$i->id]['quantity_pieces'],
   'discrepancy_note'=>($map[(int)$i->id]['discrepancy_note']??null)?:$reason,
  ])->values()->all();
  $approval=QtyChangeApproval::withoutGlobalScopes()->create([
   'store_id'=>(int)$actor->store_id,'type'=>$type,'status'=>QtyChangeApproval::STATUS_PENDING,
   'stock_location_id'=>(int)$warehouse->id,'stock_transfer_order_id'=>(int)$order->id,
   'items'=>$lines,'reason'=>$reason,'requested_by'=>(int)$actor->id,'pending_key'=>$pendingKey,
  ]);
  $order->status=StockTransferOrder::STATUS_AWAITING_QTY_APPROVAL;$order->save();
  AuditLog::query()->create(['store_id'=>$actor->store_id,'actor_id'=>$actor->id,'target_type'=>'qty_change_approval','entity_id'=>$approval->id,'action'=>'qty_approval.requested','changes'=>['type'=>$type,'status'=>QtyChangeApproval::STATUS_PENDING,'stock_location_id'=>(int)$warehouse->id,'stock_transfer_order_id'=>(int)$order->id,'items'=>$lines,'reason'=>$reason,'requested_by'=>(int)$actor->id],'ip_address'=>null,'user_agent'=>null]);
  $approval->load(['stockLocation','requester','reviewer']);
  $kind=$type===QtyChangeApproval::TYPE_SUPPLIER_RECEIPT?'penerimaan gudang luar dari Store':'penyerahan mutasi ke Store';
  $effect=$type===QtyChangeApproval::TYPE_SUPPLIER_RECEIPT?'Stok Store belum berkurang dan gudang belum bertambah':'Stok belum bergerak dan penerimaan Store belum bisa dilanjutkan';
  $this->notifications->notifyAdmins((int)$actor->store_id,(int)$actor->id,'qty_approval.requested','Persetujuan perubahan qty gudang',"{$actor->name} mengajukan selisih qty {$kind} transfer #{$order->id} di {$warehouse->label()}: {$approval->summary()}. {$effect} sampai Anda menyetujui di menu Persetujuan Qty.",'qty_approval',(int)$approval->id,'/admin/persetujuan-qty','qty_approval:'.$approval->id.':requested');
  return ['order'=>$this->load($order),'qty_approval'=>$approval,'approval_required'=>true];
 }

 /** Periksa ketersediaan semua item penyerahan sebelum ada yang berubah. */
 private function validateHandoverAvailability(StockTransferOrder $order,$map):?array{
  $warehouse=$order->fromStockLocation;
  foreach($order->items as $item){
   $qty=(int)$map[(int)$item->id]['quantity_pieces'];
   $p=Product::query()->lockForUpdate()->find($item->product_id);
   if(!$p)return $this->error('NOT_FOUND','Barang transfer tidak ditemukan.',404);
   $this->locations->ensureProductRows($p);$row=$this->row($p,$warehouse);
   $own=(int)$item->planned_pieces;
   $available=(int)$row->quantity_pieces-(int)$row->reserved_pieces-(int)$row->transfer_reserved_pieces+$own-$this->locations->heldPiecesAtLocation((int)$p->id,(int)$warehouse->id);
   if($qty>$available)return $this->error('INSUFFICIENT_AVAILABLE_STOCK','Qty diserahkan melebihi stok tersedia gudang luar.',422,['product_id'=>(int)$p->id,'available_pieces'=>max(0,$available),'requested_pieces'=>$qty]);
  }
  return null;
 }

 private function applyHandover(User $actor,StockTransferOrder $order,$map,?string $note,int $notifyExceptId):array{
  $invalid=$this->validateHandoverAvailability($order,$map);
  if($invalid!==null)return $invalid;
  $warehouse=$order->fromStockLocation;
  foreach($order->items as $item){
   $qty=(int)$map[(int)$item->id]['quantity_pieces'];
   $p=Product::query()->lockForUpdate()->find($item->product_id);
   $row=$this->row($p,$warehouse);$own=(int)$item->planned_pieces;
   $row->transfer_reserved_pieces=max(0,(int)$row->transfer_reserved_pieces-$own+$qty);$row->save();
   $item->handed_over_pieces=$qty;$item->discrepancy_note=$map[(int)$item->id]['discrepancy_note']??($qty!==$own?'Qty diserahkan berbeda dari permintaan.':null);$item->save();
  }
  $order->status=StockTransferOrder::STATUS_AWAITING_RECEIPT;$order->handed_over_by=(int)$actor->id;$order->handed_over_at=now();if($note)$order->note=trim(($order->note?$order->note.' ':'').$note);$order->save();
  $this->audit($actor,$order,'stock_transfer_order.handed_over',[]);
  $this->notifications->notifyAdmins((int)$actor->store_id,$notifyExceptId,'stock_transfer_order.handed_over','Barang mutasi diserahkan admin gudang',"{$actor->name} menyerahkan mutasi #{$order->id} dari {$warehouse->label()}: ".$this->summary($order->fresh('items')).". Stok gudang belum berkurang; kurangi dan tambahkan ke Store setelah Anda submit penerimaan.",'stock_transfer_order',(int)$order->id,'/riwayat-transfer/'.$order->id,'stock_transfer_order:'.$order->id.':handed_over');
  return ['order'=>$this->load($order)];
 }

 private function applyReceive(User $actor,StockTransferOrder $order,$map,?string $note,int $notifyExceptId):array{
  $supplier=$order->type===StockTransferOrder::TYPE_SUPPLIER_INBOUND;
  // Validasi semua item dulu agar tidak ada stok bergerak sebagian.
  $products=[];
  foreach($order->items as $item){
   $qty=(int)$map[(int)$item->id]['quantity_pieces'];
   if(!$supplier&&$qty>(int)$item->handed_over_pieces)return $this->error('RECEIVED_EXCEEDS_HANDED_OVER','Qty diterima tidak boleh melebihi qty diserahkan admin gudang.',422,['item_id'=>(int)$item->id,'handed_over_pieces'=>(int)$item->handed_over_pieces,'received_pieces'=>$qty]);
   $p=Product::query()->lockForUpdate()->find($item->product_id);if(!$p)return $this->error('NOT_FOUND','Barang transfer tidak ditemukan.',404);
   $this->locations->ensureProductRows($p);$products[(int)$item->id]=$p;
   if($supplier){
    // Kirim Store -> gudang luar: qty diterima (termasuk selisih
    // yang disetujui admin utama) tidak boleh melebihi stok Store
    // tersedia ditambah reservasi kiriman ini sendiri. Kiriman lama
    // sebelum aturan satu pintu belum punya reservasi/from Store;
    // validasi yang sama tetap berlaku tanpa tambahan reservasi.
    $storeLoc=$order->fromStockLocation??$this->locations->ensureStoreLocation((int)$order->store_id);
    $ownReserved=$order->from_stock_location_id!==null?(int)$item->planned_pieces:0;
    $entry=collect($this->locations->availabilityByLocation($p))->firstWhere('location.id',(int)$storeLoc->id);
    $available=(int)($entry['available_pieces']??0)+$ownReserved;
    if($qty>$available)return $this->error('INSUFFICIENT_AVAILABLE_STOCK','Qty diterima melebihi stok Store tersedia. Stok tidak bergerak; periksa stok Store atau ajukan qty yang mencukupi.',422,['product_id'=>(int)$p->id,'available_pieces'=>max(0,$available),'requested_pieces'=>$qty,'source_stock_location_id'=>(int)$storeLoc->id]);
   }else{
    $fromRow=$this->row($p,$order->fromStockLocation);
    if($qty>(int)$fromRow->quantity_pieces)return $this->error('INSUFFICIENT_AVAILABLE_STOCK','Stok gudang asal sudah tidak mencukupi qty diterima.',422,['product_id'=>(int)$p->id,'available_pieces'=>(int)$fromRow->quantity_pieces,'requested_pieces'=>$qty]);
   }
  }
  foreach($order->items as $item){
   $qty=(int)$map[(int)$item->id]['quantity_pieces'];$p=$products[(int)$item->id];
   if($supplier){
    $from=$order->fromStockLocation??$this->locations->ensureStoreLocation((int)$order->store_id);$to=$order->toStockLocation;
    $fromRow=$this->row($p,$from);$toRow=$this->row($p,$to);
    $fromBefore=(int)$fromRow->quantity_pieces;$toBefore=(int)$toRow->quantity_pieces;$agg=(int)$p->sellable_stock;
    $fromRow->quantity_pieces=$fromBefore-$qty;
    if($order->from_stock_location_id!==null)$fromRow->transfer_reserved_pieces=max(0,(int)$fromRow->transfer_reserved_pieces-(int)$item->planned_pieces);
    $fromRow->save();
    $toRow->quantity_pieces=$toBefore+$qty;$toRow->save();
    if($qty>0){$pair=(string)Str::uuid();
     $actors="dikirim ".($order->creator?->name??'admin utama').", diterima {$actor->name}";
     $this->movement($actor,$p,$from,$from,$to,'transfer_out',-$qty,$agg,$agg,$fromBefore,$fromBefore-$qty,$order,"Kirim Store ke {$to->label()} ({$actors})",$pair);
     $this->movement($actor,$p,$to,$from,$to,'transfer_in',$qty,$agg,$agg,$toBefore,$toBefore+$qty,$order,"Kirim Store ke {$to->label()} ({$actors})",$pair);}
   }else{
    $from=$order->fromStockLocation;$to=$order->toStockLocation;$fromRow=$this->row($p,$from);$toRow=$this->row($p,$to);
    $fromBefore=(int)$fromRow->quantity_pieces;$toBefore=(int)$toRow->quantity_pieces;$agg=(int)$p->sellable_stock;
    $fromRow->quantity_pieces=$fromBefore-$qty;$fromRow->transfer_reserved_pieces=max(0,(int)$fromRow->transfer_reserved_pieces-(int)$item->handed_over_pieces);$fromRow->save();
    $toRow->quantity_pieces=$toBefore+$qty;$toRow->save();
    if($qty>0){$pair=(string)Str::uuid();
     $actors="dibuat ".($order->creator?->name??'admin').", diserahkan ".($order->handedOverBy?->name??'admin gudang').", diterima {$actor->name}";
     $this->movement($actor,$p,$from,$from,$to,'transfer_out',-$qty,$agg,$agg,$fromBefore,$fromBefore-$qty,$order,"Mutasi {$from->label()} ke Store ({$actors})",$pair);
     $this->movement($actor,$p,$to,$from,$to,'transfer_in',$qty,$agg,$agg,$toBefore,$toBefore+$qty,$order,"Mutasi {$from->label()} ke Store ({$actors})",$pair);}
   }
   $p->has_stock_history=true;$p->inventory_revision=((int)($p->inventory_revision??1))+1;$p->version=((int)$p->version)+1;$p->save();
   InventoryBroadcaster::dispatchAfterCommit((int)$p->id,(int)$p->inventory_revision,'stock_transfer_order_received',(int)$actor->store_id);
   $expected=$supplier?(int)$item->planned_pieces:(int)$item->handed_over_pieces;
   $item->received_pieces=$qty;if($qty!==$expected)$item->discrepancy_note=$map[(int)$item->id]['discrepancy_note']??($item->discrepancy_note?:'Qty diterima berbeda dari qty '.($supplier?'kiriman.':'diserahkan.'));$item->save();
  }
  $order->status=StockTransferOrder::STATUS_COMPLETED;$order->received_by=(int)$actor->id;$order->received_at=now();if($note)$order->note=trim(($order->note?$order->note.' ':'').$note);$order->save();
  $this->audit($actor,$order,'stock_transfer_order.received',[]);
  $summary=$this->summary($order->fresh('items'));
  if($supplier)$this->notifications->notifyAdmins((int)$actor->store_id,$notifyExceptId,'stock_transfer_order.store_to_warehouse_received','Kiriman Store diterima gudang luar',"{$actor->name} menerima kiriman dari Store #{$order->id} di {$order->toStockLocation->label()}: {$summary}. Stok Store sudah berkurang dan gudang luar bertambah.",'stock_transfer_order',(int)$order->id,'/riwayat-transfer/'.$order->id,'stock_transfer_order:'.$order->id.':received');
  else $this->notifications->notifyChecklistLocationUsers(storeId:(int)$actor->store_id,exceptUserId:$notifyExceptId,type:'stock_transfer_order.mutation_received',title:'Mutasi diterima di Store',body:"{$actor->name} menerima mutasi #{$order->id} di Store: {$summary}. Stok {$order->fromStockLocation->label()} sudah berkurang dan Store bertambah.",targetType:'stock_transfer_order',targetId:(int)$order->id,targetPath:'/riwayat-transfer/'.$order->id,dedupeKey:'stock_transfer_order:'.$order->id.':received',locationIds:[(int)$order->from_stock_location_id]);
  return ['order'=>$this->load($order)];
 }

 public function cancel(User $actor,int $id):array{
  return DB::transaction(function()use($actor,$id){
   $order=$this->lockVisible($actor,$id);if(!$order)return $this->error('NOT_FOUND','Transfer tidak ditemukan.',404);
   if(in_array($order->status,[StockTransferOrder::STATUS_COMPLETED,StockTransferOrder::STATUS_CANCELLED],true))return $this->error('INVALID_TRANSFER_STATUS','Transfer selesai/dibatalkan tidak bisa dibatalkan.',422,['status'=>$order->status]);
   // Admin utama boleh batal kapan pun sebelum selesai. Pembuat
   // admin gudang hanya boleh batal mutasinya sendiri sebelum
   // checklist penyerahan disubmit (awaiting_handover).
   if(!$actor->isAdministrator()){
    if(!$actor->isAdminGudang()||(int)$order->created_by!==(int)$actor->id)return $this->error('FORBIDDEN','Hanya admin utama atau pembuat transfer yang bisa membatalkan transfer ini.',403);
    if($order->status!==StockTransferOrder::STATUS_AWAITING_HANDOVER)return $this->error('INVALID_TRANSFER_STATUS','Mutasi yang checklist penyerahannya sudah disubmit hanya bisa dibatalkan admin utama sebelum selesai.',422,['status'=>$order->status]);
   }
   // Batal saat menunggu persetujuan qty: pengajuan ikut ditutup
   // sebagai ditolak agar tidak ada pending menggantung.
   QtyChangeApproval::withoutGlobalScopes()->where('stock_transfer_order_id',$order->id)->where('status',QtyChangeApproval::STATUS_PENDING)
    ->update(['status'=>QtyChangeApproval::STATUS_REJECTED,'reviewed_by'=>(int)$actor->id,'reviewed_at'=>now(),'review_note'=>'Transfer dibatalkan Admin Utama.','pending_key'=>null]);
   // Lepas reservasi lokasi asal kedua arah. Kiriman lama sebelum
   // aturan satu pintu (from kosong) belum punya reservasi Store,
   // jadi tidak ada yang dilepas untuknya.
   if($order->from_stock_location_id!==null){foreach($order->items as $item){$p=Product::query()->lockForUpdate()->find($item->product_id);if($p){$row=$this->row($p,$order->fromStockLocation);$held=$item->handed_over_pieces!==null?(int)$item->handed_over_pieces:(int)$item->planned_pieces;$row->transfer_reserved_pieces=max(0,(int)$row->transfer_reserved_pieces-$held);$row->save();}}}
   $order->status=StockTransferOrder::STATUS_CANCELLED;$order->cancelled_by=(int)$actor->id;$order->cancelled_at=now();$order->save();$this->audit($actor,$order,'stock_transfer_order.cancelled',[]);
   $summary=$this->summary($order->fresh('items'));
   $kind=$order->type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?'kiriman Store ke gudang luar':'mutasi ke Store';
   $effect='Reservasi dilepas dan stok tidak bergerak.';
   if($actor->isAdministrator()){
    $warehouseId=(int)($order->type===StockTransferOrder::TYPE_SUPPLIER_INBOUND?$order->to_stock_location_id:$order->from_stock_location_id);
    $this->notifications->notifyChecklistLocationUsers(storeId:(int)$actor->store_id,exceptUserId:(int)$actor->id,type:'stock_transfer_order.cancelled',title:'Transfer dibatalkan admin utama',body:"{$actor->name} membatalkan {$kind} #{$order->id}: {$summary}. {$effect}",targetType:'stock_transfer_order',targetId:(int)$order->id,targetPath:'/riwayat-transfer/'.$order->id,dedupeKey:'stock_transfer_order:'.$order->id.':cancelled',locationIds:[$warehouseId]);
   }else{
    $this->notifications->notifyAdmins((int)$actor->store_id,(int)$actor->id,'stock_transfer_order.cancelled','Mutasi dibatalkan admin gudang',"{$actor->name} membatalkan {$kind} #{$order->id}: {$summary}. {$effect}",'stock_transfer_order',(int)$order->id,'/riwayat-transfer/'.$order->id,'stock_transfer_order:'.$order->id.':cancelled');
   }
   return ['order'=>$this->load($order)];
  },3);
 }
 public function visibleQuery(User $actor){
  $q=StockTransferOrder::withoutGlobalScopes()->where('store_id',$actor->store_id)->with(['items','fromStockLocation','toStockLocation','creator','handedOverBy','receivedBy','cancelledBy','pendingQtyApproval.requester','pendingQtyApproval.stockLocation']);
  if($actor->isAdminGudang())$q->where(fn($x)=>$x->where('from_stock_location_id',$actor->stock_location_id)->orWhere('to_stock_location_id',$actor->stock_location_id));
  return $q;
 }
 private function lockVisible(User $actor,int $id):?StockTransferOrder{return $this->visibleQuery($actor)->lockForUpdate()->find($id);}
 private function load(StockTransferOrder $o):StockTransferOrder{return $o->load(['items','fromStockLocation','toStockLocation','creator','handedOverBy','receivedBy','cancelledBy','pendingQtyApproval.requester','pendingQtyApproval.stockLocation']);}
 public function loadOrder(StockTransferOrder $o):StockTransferOrder{return $this->load($o);}
 private function row(Product $p,StockLocation $loc):ProductStockLocation{return ProductStockLocation::withoutGlobalScopes()->firstOrCreate(['product_id'=>$p->id,'stock_location_id'=>$loc->id],['store_id'=>$p->store_id,'quantity_pieces'=>0,'reserved_pieces'=>0,'transfer_reserved_pieces'=>0]);}
 private function summary(StockTransferOrder $o):string{return $o->items->map(fn($i)=>"{$i->product_name_snapshot} ({$i->item_code_snapshot}) ".($i->received_pieces!==null?"diterima {$i->received_pieces}":($i->handed_over_pieces!==null?"diserahkan {$i->handed_over_pieces}":"direncanakan {$i->planned_pieces}"))." pcs")->implode(', ');}
 private function movement(User $actor,Product $p,StockLocation $loc,?StockLocation $from,?StockLocation $to,string $type,int $delta,int $aggBefore,int $aggAfter,int $locBefore,int $locAfter,StockTransferOrder $order,string $notes,?string $pair=null):void{
  StockMovement::withoutGlobalScopes()->create(['store_id'=>(int)$actor->store_id,'product_id'=>(int)$p->id,'stock_location_id'=>(int)$loc->id,'from_stock_location_id'=>$from?(int)$from->id:null,'to_stock_location_id'=>$to?(int)$to->id:null,'item_code_snapshot'=>$p->item_code,'product_name_snapshot'=>$p->name,'stock_bucket'=>StockMovement::BUCKET_SELLABLE,'movement_type'=>$type,'quantity_delta'=>$delta,'balance_before'=>$aggBefore,'balance_after'=>$aggAfter,'location_balance_before'=>$locBefore,'location_balance_after'=>$locAfter,'reserved_before'=>0,'reserved_after'=>0,'reference_type'=>'stock_transfer_order','reference_id'=>(int)$order->id,'pair_group_id'=>$pair,'actor_id'=>(int)$actor->id,'notes'=>$notes]);
 }
 private function audit(User $actor,StockTransferOrder $o,string $action,array $changes,?string $ip=null,?string $ua=null):void{AuditLog::query()->create(['store_id'=>$actor->store_id,'actor_id'=>$actor->id,'target_type'=>'stock_transfer_order','entity_id'=>$o->id,'action'=>$action,'changes'=>array_merge(['type'=>$o->type,'status'=>$o->status],$changes),'ip_address'=>$ip,'user_agent'=>$ua]);}
 private function error(string $c,string $m,int $s,array $d=[]):array{return ['error'=>[$c,$m,$s,$d]];}
}
