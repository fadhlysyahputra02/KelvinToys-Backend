<?php
namespace App\Models;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
class StockTransferOrder extends Model {
 use BelongsToStore;
 public const TYPE_SUPPLIER_INBOUND='supplier_inbound';
 public const TYPE_WAREHOUSE_TO_STORE='warehouse_to_store';
 public const STATUS_AWAITING_HANDOVER='awaiting_handover';
 public const STATUS_AWAITING_RECEIPT='awaiting_receipt';
 public const STATUS_AWAITING_QTY_APPROVAL='awaiting_qty_approval';
 public const STATUS_COMPLETED='completed';
 public const STATUS_CANCELLED='cancelled';
 protected $fillable=['store_id','type','status','from_stock_location_id','to_stock_location_id','created_by','handed_over_by','handed_over_at','received_by','received_at','cancelled_by','cancelled_at','note','idempotency_key','payload_hash'];
 protected function casts():array{return ['store_id'=>'integer','from_stock_location_id'=>'integer','to_stock_location_id'=>'integer','created_by'=>'integer','handed_over_by'=>'integer','received_by'=>'integer','cancelled_by'=>'integer','handed_over_at'=>'datetime','received_at'=>'datetime','cancelled_at'=>'datetime'];}
 public function items():HasMany{return $this->hasMany(StockTransferOrderItem::class);}
 /** Pengajuan perubahan qty admin gudang yang sedang menunggu persetujuan admin utama. */
 public function pendingQtyApproval():HasOne{return $this->hasOne(QtyChangeApproval::class,'stock_transfer_order_id')->where('status',QtyChangeApproval::STATUS_PENDING);}
 public function fromStockLocation():BelongsTo{return $this->belongsTo(StockLocation::class,'from_stock_location_id');}
 public function toStockLocation():BelongsTo{return $this->belongsTo(StockLocation::class,'to_stock_location_id');}
 public function creator():BelongsTo{return $this->belongsTo(User::class,'created_by');}
 public function handedOverBy():BelongsTo{return $this->belongsTo(User::class,'handed_over_by');}
 public function receivedBy():BelongsTo{return $this->belongsTo(User::class,'received_by');}
 public function cancelledBy():BelongsTo{return $this->belongsTo(User::class,'cancelled_by');}
 private function userArray(?User $u,?int $id):?array{return $id===null?null:['id'=>$id,'name'=>$u?->name,'username'=>$u?->username];}
 public function statusLabel():string{return match($this->status){self::STATUS_AWAITING_HANDOVER=>'Menunggu penyerahan admin gudang',self::STATUS_AWAITING_RECEIPT=>$this->type===self::TYPE_SUPPLIER_INBOUND?'Menunggu penerimaan admin gudang':'Menunggu penerimaan admin utama di Store',self::STATUS_AWAITING_QTY_APPROVAL=>'Menunggu persetujuan qty Admin Utama (stok belum berubah)',self::STATUS_COMPLETED=>'Selesai',self::STATUS_CANCELLED=>'Dibatalkan',default=>$this->status};}
 public function narrative():string{
  $from=$this->fromStockLocation?->label()??'Store'; $to=$this->toStockLocation?->label()??'Gudang';
  $items=$this->relationLoaded('items')?$this->items->map(fn($i)=>"{$i->product_name_snapshot} ({$i->item_code_snapshot}) direncanakan {$i->planned_pieces} pcs".($i->handed_over_pieces!==null?", diserahkan {$i->handed_over_pieces} pcs":'').($i->received_pieces!==null?", diterima {$i->received_pieces} pcs":''))->implode('; '):'';
  $kind=$this->type===self::TYPE_SUPPLIER_INBOUND?'Kirim Store ke gudang luar':'Mutasi gudang luar ke Store';
  $actors='Dibuat oleh '.($this->creator?->name??'pengguna #'.$this->created_by);
  if($this->handed_over_by!==null)$actors.=', diserahkan oleh '.($this->handedOverBy?->name??'pengguna #'.$this->handed_over_by);
  if($this->received_by!==null)$actors.=', diterima oleh '.($this->receivedBy?->name??'pengguna #'.$this->received_by);
  if($this->cancelled_by!==null)$actors.=', dibatalkan oleh '.($this->cancelledBy?->name??'pengguna #'.$this->cancelled_by);
  return "{$kind} #{$this->id} dari {$from} ke {$to}: {$items}. {$actors}. Status: {$this->statusLabel()}.";
 }
 public function toApiArray():array{
  return ['id'=>(int)$this->id,'type'=>$this->type,'status'=>$this->status,'status_label'=>$this->statusLabel(),
  'from_stock_location_id'=>$this->from_stock_location_id!==null?(int)$this->from_stock_location_id:null,
  'from_location_name'=>$this->fromStockLocation?->name,'from_location_label'=>$this->fromStockLocation?->label(),
  'to_stock_location_id'=>(int)$this->to_stock_location_id,'to_location_name'=>$this->toStockLocation?->name,'to_location_label'=>$this->toStockLocation?->label(),
  'note'=>$this->note,'created_by'=>$this->userArray($this->creator,(int)$this->created_by),
  'handed_over_by'=>$this->userArray($this->handedOverBy,$this->handed_over_by!==null?(int)$this->handed_over_by:null),'handed_over_at'=>$this->handed_over_at?->toIso8601String(),
  'received_by'=>$this->userArray($this->receivedBy,$this->received_by!==null?(int)$this->received_by:null),'received_at'=>$this->received_at?->toIso8601String(),
  'cancelled_by'=>$this->userArray($this->cancelledBy,$this->cancelled_by!==null?(int)$this->cancelled_by:null),'cancelled_at'=>$this->cancelled_at?->toIso8601String(),
  'items'=>($this->relationLoaded('items')?$this->items:collect())->map(fn($i)=>$i->toApiArray())->values()->all(),
  'pending_qty_approval'=>$this->relationLoaded('pendingQtyApproval')&&$this->pendingQtyApproval!==null?$this->pendingQtyApproval->toApiArray():null,
  'narrative'=>$this->narrative(),'created_at'=>$this->created_at?->toIso8601String(),'updated_at'=>$this->updated_at?->toIso8601String()];
 }
}
