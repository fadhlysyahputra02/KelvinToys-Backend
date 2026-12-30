<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class StockTransferOrderItem extends Model {
 protected $fillable=['stock_transfer_order_id','product_id','item_code_snapshot','product_name_snapshot','planned_pieces','handed_over_pieces','received_pieces','discrepancy_note'];
 protected function casts():array{return ['stock_transfer_order_id'=>'integer','product_id'=>'integer','planned_pieces'=>'integer','handed_over_pieces'=>'integer','received_pieces'=>'integer'];}
 public function order():BelongsTo{return $this->belongsTo(StockTransferOrder::class,'stock_transfer_order_id');}
 public function product():BelongsTo{return $this->belongsTo(Product::class)->withTrashed();}
 public function toApiArray():array{
  $planned=(int)$this->planned_pieces;$handed=$this->handed_over_pieces!==null?(int)$this->handed_over_pieces:null;$received=$this->received_pieces!==null?(int)$this->received_pieces:null;
  return ['id'=>(int)$this->id,'product_id'=>$this->product_id!==null?(int)$this->product_id:null,'product_code'=>$this->item_code_snapshot,'product_name'=>$this->product_name_snapshot,
  'planned_pieces'=>$planned,'handed_over_pieces'=>$handed,'received_pieces'=>$received,
  'handover_difference_pieces'=>$handed===null?null:$handed-$planned,
  'receipt_difference_pieces'=>$received===null?null:$received-($handed??$planned),
  'discrepancy_note'=>$this->discrepancy_note];
 }
}
