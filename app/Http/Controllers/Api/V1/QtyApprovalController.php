<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\QtyChangeApproval;
use App\Services\QtyApprovalService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Persetujuan perubahan qty admin gudang: admin utama melihat dan
 * memutuskan semua pengajuan tokonya; admin gudang melihat status
 * pengajuannya sendiri (menunggu/disetujui/ditolak).
 */
class QtyApprovalController extends Controller
{
    public function __construct(private readonly QtyApprovalService $approvals) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                QtyChangeApproval::STATUS_PENDING,
                QtyChangeApproval::STATUS_APPROVED,
                QtyChangeApproval::STATUS_REJECTED,
            ])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->approvals->visibleQuery($request->user())->orderByDesc('id');
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        $page = $query->paginate((int) ($validated['per_page'] ?? 25));

        return ApiResponse::success([
            'items' => collect($page->items())->map(fn (QtyChangeApproval $a): array => $a->toApiArray())->all(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $approval = $this->approvals->visibleQuery($request->user())->find($id);

        return $approval !== null
            ? ApiResponse::success($approval->toApiArray())
            : ApiResponse::error('NOT_FOUND', 'Pengajuan persetujuan qty tidak ditemukan.', 404);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->respond($this->approvals->approve(
            $request->user(), $id, $validated['note'] ?? null, $request->ip(), $request->userAgent(),
        ));
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->respond($this->approvals->reject(
            $request->user(), $id, $validated['note'] ?? null, $request->ip(), $request->userAgent(),
        ));
    }

    private function respond(array $result): JsonResponse
    {
        if (! empty($result['error'])) {
            [$code, $message, $status, $details] = $result['error'];

            return ApiResponse::error($code, $message, $status, $details);
        }

        return ApiResponse::success([
            'qty_approval' => $result['approval']->toApiArray(),
            'transfer' => ($result['transfer'] ?? null)?->toApiArray(),
        ]);
    }
}
