<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Models\StockTransferOrder;
use App\Models\User;
use App\Services\StockTransferOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class StockTransferOrderController extends Controller{
 public function __construct(private readonly StockTransferOrderService $orders){}
 public function index(Request $request):JsonResponse{
  $v=$request->validate(['type'=>['nullable',Rule::in([StockTransferOrder::TYPE_SUPPLIER_INBOUND,StockTransferOrder::TYPE_WAREHOUSE_TO_STORE])],'status'=>['nullable',Rule::in([StockTransferOrder::STATUS_AWAITING_HANDOVER,StockTransferOrder::STATUS_AWAITING_RECEIPT,StockTransferOrder::STATUS_AWAITING_QTY_APPROVAL,StockTransferOrder::STATUS_COMPLETED,StockTransferOrder::STATUS_CANCELLED])],'per_page'=>['nullable','integer','min:1','max:100']]);
  $actor=$request->user();$q=$this->orders->visibleQuery($actor)->orderByDesc('id');
  if(!empty($v['type']))$q->where('type',$v['type']);if(!empty($v['status']))$q->where('status',$v['status']);
  $page=$q->paginate((int)($v['per_page']??25));
  return ApiResponse::success(['items'=>collect($page->items())->map(fn($o)=>$o->toApiArray())->all(),'pagination'=>['current_page'=>$page->currentPage(),'per_page'=>$page->perPage(),'total'=>$page->total(),'last_page'=>$page->lastPage()]]);
 }
 public function show(Request $request,int $id):JsonResponse{$o=$this->orders->visibleQuery($request->user())->find($id);return $o?ApiResponse::success($o->toApiArray()):ApiResponse::error('NOT_FOUND','Transfer tidak ditemukan.',404);}
 public function store(Request $request):JsonResponse{$v=$request->validate(['type'=>['required',Rule::in([StockTransferOrder::TYPE_SUPPLIER_INBOUND,StockTransferOrder::TYPE_WAREHOUSE_TO_STORE])]]);return $this->create($request,$v['type']);}
 public function storeSupplierInbound(Request $request):JsonResponse{return $this->create($request,StockTransferOrder::TYPE_SUPPLIER_INBOUND);}
 public function storeMutation(Request $request):JsonResponse{return $this->create($request,StockTransferOrder::TYPE_WAREHOUSE_TO_STORE);}
 private function create(Request $request,string $type):JsonResponse{
  $v=$request->validate(['warehouse_stock_location_id'=>['nullable','integer','min:1'],'items'=>['required','array','min:1','max:100'],'items.*.product_id'=>['required','integer','min:1','distinct'],'items.*.quantity_pieces'=>['required','integer','min:1','max:100000000'],'note'=>['nullable','string','max:500'],'idempotency_key'=>['nullable','string','max:128']]);
  $actor=$request->user();$warehouseId=$v['warehouse_stock_location_id']??null;
  // Admin gudang boleh mengosongkan gudang asal: server memakai
  // gudang tugasnya. Mengirim gudang lain tetap ditolak service.
  if($warehouseId===null&&$type===StockTransferOrder::TYPE_WAREHOUSE_TO_STORE&&$actor->isAdminGudang()&&$actor->stock_location_id!==null)$warehouseId=(int)$actor->stock_location_id;
  if($warehouseId===null)throw ValidationException::withMessages(['warehouse_stock_location_id'=>['Gudang luar wajib dipilih.']]);
  $r=$this->orders->create($actor,$type,(int)$warehouseId,$v['items'],$v['note']??null,$v['idempotency_key']??$request->header('Idempotency-Key'),$request->ip(),$request->userAgent());
  return $this->respond($r,201);
 }
 public function handover(Request $request,int $id):JsonResponse{$v=$this->checklist($request);return $this->respond($this->orders->handover($request->user(),$id,$v['items'],$v['note']??null,$v['reason']??null));}
 public function receive(Request $request,int $id):JsonResponse{$v=$this->checklist($request);return $this->respond($this->orders->receive($request->user(),$id,$v['items'],$v['note']??null,$v['reason']??null));}
 public function cancel(Request $request,int $id):JsonResponse{return $this->respond($this->orders->cancel($request->user(),$id));}
 private function checklist(Request $request):array{return $request->validate(['items'=>['required','array','min:1','max:100'],'items.*.item_id'=>['required','integer','min:1','distinct'],'items.*.quantity_pieces'=>['required','integer','min:0','max:100000000'],'items.*.discrepancy_note'=>['nullable','string','max:500'],'note'=>['nullable','string','max:500'],'reason'=>['nullable','string','min:3','max:500']]);}
 private function respond(array $r,int $status=200):JsonResponse{if(!empty($r['error'])){[$c,$m,$s,$d]=$r['error'];return ApiResponse::error($c,$m,$s,$d);}$approvalRequired=(bool)($r['approval_required']??false);return ApiResponse::success(array_merge($r['order']->toApiArray(),['idempotent_replay'=>(bool)($r['idempotent_replay']??false),'approval_required'=>$approvalRequired,'qty_approval'=>isset($r['qty_approval'])?$r['qty_approval']->toApiArray():null,'message'=>$approvalRequired?'Qty berbeda dari rencana: pengajuan terkirim dan stok belum berubah. Menunggu persetujuan Admin Utama.':null,]),$approvalRequired?202:$status);}
}
