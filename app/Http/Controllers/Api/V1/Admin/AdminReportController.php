<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminReportController extends Controller
{
    public function __construct(private readonly ReportService $reportService)
    {
    }

    public function summary(Request $request): JsonResponse
    {
        $parsed = $this->validateBaseFilters($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        return ApiResponse::success(
            $this->reportService->summary($parsed['date_from'], $parsed['date_to'], $parsed['sales_id'])
        );
    }

    public function trends(Request $request): JsonResponse
    {
        $parsed = $this->validateBaseFilters($request, [
            'grouping' => ['nullable', 'string', Rule::in(['day', 'month'])],
        ]);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        $grouping = (string) ($parsed['grouping'] ?? 'day');

        return ApiResponse::success(
            $this->reportService->trends($parsed['date_from'], $parsed['date_to'], $grouping, $parsed['sales_id'])
        );
    }

    public function bySales(Request $request): JsonResponse
    {
        $parsed = $this->validateBaseFilters($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        return ApiResponse::success(
            $this->reportService->bySales($parsed['date_from'], $parsed['date_to'], $parsed['sales_id'])
        );
    }

    public function byProduct(Request $request): JsonResponse
    {
        $parsed = $this->validateBaseFilters($request, [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort_by' => ['nullable', 'string', Rule::in(['net_sales', 'gross_profit', 'pcs_sold', 'net_pcs', 'product_id'])],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        return ApiResponse::success(
            $this->reportService->byProduct(
                dateFrom: $parsed['date_from'],
                dateTo: $parsed['date_to'],
                salesId: $parsed['sales_id'],
                perPage: (int) ($parsed['per_page'] ?? 25),
                page: (int) ($parsed['page'] ?? 1),
                sortBy: (string) ($parsed['sort_by'] ?? 'net_sales'),
                sortDir: (string) ($parsed['sort_dir'] ?? 'desc'),
            )
        );
    }

    public function sales(Request $request): JsonResponse
    {
        $parsed = $this->validateBaseFilters($request, [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort_by' => ['nullable', 'string', Rule::in(['finalized_at', 'net_total', 'gross_profit'])],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        return ApiResponse::success(
            $this->reportService->salesDetail(
                dateFrom: $parsed['date_from'],
                dateTo: $parsed['date_to'],
                salesId: $parsed['sales_id'],
                perPage: (int) ($parsed['per_page'] ?? 25),
                sortBy: (string) ($parsed['sort_by'] ?? 'finalized_at'),
                sortDir: (string) ($parsed['sort_dir'] ?? 'desc'),
            )
        );
    }

    public function returns(Request $request): JsonResponse
    {
        $parsed = $this->validateBaseFilters($request, [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort_by' => ['nullable', 'string', Rule::in(['posted_at', 'refund_due'])],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        return ApiResponse::success(
            $this->reportService->returnsDetail(
                dateFrom: $parsed['date_from'],
                dateTo: $parsed['date_to'],
                salesId: $parsed['sales_id'],
                perPage: (int) ($parsed['per_page'] ?? 25),
                sortBy: (string) ($parsed['sort_by'] ?? 'posted_at'),
                sortDir: (string) ($parsed['sort_dir'] ?? 'desc'),
            )
        );
    }

    /**
     * @param  array<string, mixed>  $extraRules
     * @return array<string, mixed>|JsonResponse
     */
    private function validateBaseFilters(Request $request, array $extraRules = []): array|JsonResponse
    {
        $rules = array_merge([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'sales_id' => ['nullable', 'integer', 'min:1'],
        ], $extraRules);

        $validated = $request->validate($rules);

        $tz = $this->reportService->businessTimezone();
        $nowLocal = CarbonImmutable::now($tz);

        $dateFrom = (string) ($validated['date_from'] ?? $nowLocal->startOfMonth()->format('Y-m-d'));
        $dateTo = (string) ($validated['date_to'] ?? $nowLocal->format('Y-m-d'));

        $fromDate = CarbonImmutable::createFromFormat('Y-m-d', $dateFrom, $tz)->startOfDay();
        $toDate = CarbonImmutable::createFromFormat('Y-m-d', $dateTo, $tz)->startOfDay();

        if ($toDate->lt($fromDate)) {
            return ApiResponse::error(
                'INVALID_DATE_RANGE',
                'date_to harus lebih besar atau sama dengan date_from.',
                422
            );
        }

        $maxDays = $this->reportService->maxRangeDays();
        $days = $fromDate->diffInDays($toDate) + 1;
        if ($days > $maxDays) {
            return ApiResponse::error(
                'REPORT_RANGE_EXCEEDED',
                "Rentang tanggal laporan maksimal {$maxDays} hari.",
                422,
                ['max_range_days' => $maxDays, 'requested_days' => $days]
            );
        }

        $validated['date_from'] = $dateFrom;
        $validated['date_to'] = $dateTo;
        $validated['sales_id'] = isset($validated['sales_id']) ? (int) $validated['sales_id'] : null;

        return $validated;
    }
}
