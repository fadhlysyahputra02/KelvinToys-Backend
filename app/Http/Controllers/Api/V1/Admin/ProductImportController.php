<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductImport;
use App\Models\User;
use App\Services\ProductImportService;
use App\Services\ProductImportTemplateService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use RuntimeException;

class ProductImportController extends Controller
{
    public function __construct(
        private readonly ProductImportService $importService,
        private readonly ProductImportTemplateService $templateService,
    ) {}

    /**
     * Unduh template Excel import barang.
     */
    public function template(): Response
    {
        $path = tempnam(sys_get_temp_dir(), 'kelvin-template-');
        if ($path === false) {
            throw new RuntimeException('Gagal membuat file sementara template import.');
        }

        try {
            $this->templateService->writeTo($path);
            $contents = file_get_contents($path);
        } finally {
            @unlink($path);
        }

        if ($contents === false || $contents === '') {
            throw new RuntimeException('Template import yang dihasilkan kosong.');
        }

        // Kembalikan isi file sebagai body respons biasa dengan
        // Content-Length eksplisit, bukan BinaryFileResponse
        // deleteFileAfterSend: aplikasi web membaca bytes lewat XHR,
        // dan body kosong membuat penyimpanan file di browser gagal.
        // Template hanya beberapa KB, aman dimuat ke memori.
        return response($contents, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.ProductImportTemplateService::FILE_NAME.'"',
            'Content-Length' => (string) strlen($contents),
        ]);
    }

    /**
     * Pratinjau + validasi file tanpa menyimpan apa pun.
     */
    public function preview(Request $request): JsonResponse
    {
        $validated = $this->validateUpload($request);

        /** @var User $actor */
        $actor = $request->user();
        $file = $validated['file'];

        $result = $this->importService->preview(
            path: $file->getRealPath(),
            extension: $this->extensionOf($file->getClientOriginalName()),
            mode: $validated['mode'],
            fileName: $file->getClientOriginalName(),
            actor: $actor,
        );

        return $this->respond($result);
    }

    /**
     * Eksekusi import. Idempotency key per sesi mencegah klik ganda dan
     * retry jaringan menggandakan barang/stok awal.
     */
    public function store(Request $request): JsonResponse
    {
        // File maksimum 5.000 baris dengan stok awal dapat melewati batas
        // eksekusi PHP bawaan di VPS kecil; import berjalan per chunk
        // transaksi sehingga aman diberi waktu lebih panjang.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $validated = $this->validateUpload($request, withIdempotencyKey: true);

        /** @var User $actor */
        $actor = $request->user();
        $file = $validated['file'];

        $result = $this->importService->import(
            path: $file->getRealPath(),
            extension: $this->extensionOf($file->getClientOriginalName()),
            mode: $validated['mode'],
            idempotencyKey: trim($validated['idempotency_key']),
            fileName: $file->getClientOriginalName(),
            actor: $actor,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return $this->respond($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateUpload(Request $request, bool $withIdempotencyKey = false): array
    {
        $rules = [
            'file' => [
                'required',
                'file',
                'max:'.ProductImportService::MAX_FILE_KB,
            ],
            'mode' => [
                'nullable',
                'string',
                Rule::in([
                    ProductImport::MODE_SKIP_DUPLICATES,
                    ProductImport::MODE_UPDATE_EXISTING,
                ]),
            ],
        ];

        if ($withIdempotencyKey) {
            $rules['idempotency_key'] = ['required', 'string', 'min:8', 'max:128'];
        }

        $validated = $request->validate($rules, [
            'file.required' => 'File Excel/CSV wajib dipilih.',
            'file.max' => 'Ukuran file maksimal 5 MB. Bagi file menjadi beberapa bagian bila lebih besar.',
            'mode.in' => 'Mode import tidak dikenal.',
            'idempotency_key.required' => 'Idempotency key wajib dikirim.',
        ]);

        $validated['mode'] = $validated['mode'] ?? ProductImport::MODE_SKIP_DUPLICATES;

        return $validated;
    }

    private function extensionOf(string $fileName): string
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function respond(array $result): JsonResponse
    {
        if (isset($result['error'])) {
            $error = $result['error'];

            return ApiResponse::error(
                $error['code'],
                $error['message'],
                $error['status'],
                $error['details'] ?? [],
            );
        }

        return ApiResponse::success($result);
    }
}
