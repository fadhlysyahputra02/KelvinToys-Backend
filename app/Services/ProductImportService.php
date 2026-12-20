<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\ProductImport;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Support\BelowCostEvaluator;
use App\Support\IndonesianNumberParser;
use App\Support\InventoryBroadcaster;
use App\Support\ProductImportColumns;
use App\Support\ProductNameMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Import barang massal dari Excel (.xlsx) / CSV untuk satu toko.
 *
 * Alur: parse streaming (OpenSpout, hemat memori untuk ribuan baris) ->
 * validasi per baris -> klasifikasi terhadap data toko (baru/duplikat) ->
 * eksekusi per chunk dalam transaksi. Baris tidak valid tidak
 * menggagalkan seluruh file; setiap baris dilaporkan dengan nomor baris
 * Excel dan alasan berbahasa Indonesia.
 *
 * Stok awal selalu lewat StockReceiptService (type initial_stock) agar
 * penerimaan, pergerakan stok, dan modal tercatat seperti jalur resmi.
 */
class ProductImportService
{
    public const MAX_ROWS = 5000;

    public const MAX_FILE_KB = 5120;

    private const CHUNK_SIZE = 200;

    private const STALE_PROCESSING_MINUTES = 10;

    public function __construct(
        private readonly StockReceiptService $receiptService,
        private readonly AppNotificationService $notifications,
    ) {}

    /**
     * Pratinjau: parse + validasi + klasifikasi tanpa menulis apa pun.
     *
     * @return array<string, mixed>
     */
    public function preview(string $path, string $extension, string $mode, string $fileName, User $actor): array
    {
        $parsed = $this->parseAndClassify($path, $extension, $mode, $actor);
        if (isset($parsed['error'])) {
            return $parsed;
        }

        return [
            'mode' => $mode,
            'file_name' => $fileName,
            'limits' => [
                'max_rows' => self::MAX_ROWS,
                'max_file_kb' => self::MAX_FILE_KB,
            ],
            'summary' => $this->summarize($parsed['rows']),
            'rows' => array_map(fn (array $row): array => $this->publicRow($row), $parsed['rows']),
        ];
    }

    /**
     * Eksekusi import dengan idempotensi per sesi (klik ganda / retry
     * jaringan dengan key yang sama mengembalikan laporan yang sama).
     *
     * @return array<string, mixed>
     */
    public function import(
        string $path,
        string $extension,
        string $mode,
        string $idempotencyKey,
        string $fileName,
        User $actor,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $payloadHash = hash('sha256', (string) hash_file('sha256', $path).'|'.$mode);

        $claim = $this->claimImport($payloadHash, $mode, $idempotencyKey, $fileName, $actor);
        if (isset($claim['error']) || isset($claim['report'])) {
            return $claim['error'] ?? $claim['report'];
        }

        /** @var ProductImport $import */
        $import = $claim['import'];

        try {
            $parsed = $this->parseAndClassify($path, $extension, $mode, $actor);
            if (isset($parsed['error'])) {
                $import->update(['status' => ProductImport::STATUS_FAILED]);

                return $parsed;
            }

            $rows = $parsed['rows'];
            $this->executeRows($rows, $mode, $import, $fileName, $actor, $ipAddress, $userAgent);
            $this->broadcastImportSummary($rows, $actor);

            $summary = $this->summarize($rows, executed: true);
            $publicRows = array_map(fn (array $row): array => $this->publicRow($row), $rows);

            $import->update([
                'status' => ProductImport::STATUS_COMPLETED,
                'summary' => $summary,
                'rows' => $publicRows,
            ]);

            AuditLog::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'target_type' => 'product_import',
                'entity_id' => $import->id,
                'action' => 'product.import_completed',
                'changes' => [
                    'file_name' => $fileName,
                    'mode' => $mode,
                    'summary' => $summary,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            $this->notifyImportFinished($import, $summary, $fileName, $actor);

            return [
                'import_id' => $import->id,
                'mode' => $mode,
                'file_name' => $fileName,
                'summary' => $summary,
                'rows' => $publicRows,
                'idempotent_replay' => false,
            ];
        } catch (Throwable $e) {
            $import->update(['status' => ProductImport::STATUS_FAILED]);

            throw $e;
        }
    }

    /**
     * Klaim sesi import berdasarkan idempotency key.
     *
     * @return array<string, mixed>
     */
    private function claimImport(
        string $payloadHash,
        string $mode,
        string $idempotencyKey,
        string $fileName,
        User $actor,
    ): array {
        $existing = ProductImport::withoutGlobalScopes()
            ->where('store_id', $actor->store_id)
            ->where('actor_id', $actor->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            if ($existing->payload_hash !== $payloadHash) {
                return ['error' => [
                    'error' => [
                        'code' => 'IDEMPOTENCY_CONFLICT',
                        'message' => 'Idempotency key sudah digunakan untuk file atau mode yang berbeda. Muat ulang halaman import lalu coba lagi.',
                        'status' => 409,
                        'details' => [],
                    ],
                ]];
            }

            if ($existing->status === ProductImport::STATUS_COMPLETED) {
                return ['report' => [
                    'import_id' => $existing->id,
                    'mode' => $existing->mode,
                    'file_name' => $existing->file_name,
                    'summary' => $existing->summary,
                    'rows' => $existing->rows ?? [],
                    'idempotent_replay' => true,
                ]];
            }

            $isStale = $existing->updated_at === null
                || $existing->updated_at->lt(now()->subMinutes(self::STALE_PROCESSING_MINUTES));

            if ($existing->status === ProductImport::STATUS_PROCESSING && ! $isStale) {
                return ['error' => [
                    'error' => [
                        'code' => 'IMPORT_IN_PROGRESS',
                        'message' => 'Import dengan file ini sedang diproses. Tunggu sebentar, lalu periksa daftar barang sebelum mengulang.',
                        'status' => 409,
                        'details' => [],
                    ],
                ]];
            }

            // Gagal di tengah jalan atau proses lama yang macet: sesi yang
            // sama boleh dijalankan ulang. Baris yang sudah terlanjur masuk
            // terlindungi aturan duplikat dan stok awal satu kali.
            $existing->update([
                'status' => ProductImport::STATUS_PROCESSING,
                'file_name' => $fileName,
                'summary' => null,
                'rows' => null,
            ]);

            return ['import' => $existing];
        }

        try {
            $import = ProductImport::query()->create([
                'store_id' => $actor->store_id,
                'actor_id' => $actor->id,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
                'mode' => $mode,
                'file_name' => $fileName,
                'status' => ProductImport::STATUS_PROCESSING,
            ]);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['error' => [
                    'error' => [
                        'code' => 'IMPORT_IN_PROGRESS',
                        'message' => 'Import dengan file ini sedang diproses. Tunggu sebentar, lalu periksa daftar barang sebelum mengulang.',
                        'status' => 409,
                        'details' => [],
                    ],
                ]];
            }

            throw $e;
        }

        return ['import' => $import];
    }

    /**
     * Parse file, validasi tiap baris, lalu klasifikasikan terhadap
     * barang yang sudah ada di toko aktor.
     *
     * @return array<string, mixed>
     */
    private function parseAndClassify(string $path, string $extension, string $mode, User $actor): array
    {
        $raw = $this->readRows($path, $extension);
        if (isset($raw['error'])) {
            return $raw;
        }

        $rows = [];
        $seenCodes = [];

        foreach ($raw['rows'] as $rawRow) {
            $row = $this->validateRow($rawRow['row_number'], $rawRow['cells']);

            if ($row['status'] !== 'failed' && $row['item_code'] !== null) {
                $code = $row['item_code'];
                if (isset($seenCodes[$code])) {
                    $row['status'] = 'failed';
                    $row['messages'][] = "Kode barang duplikat di dalam file (sudah ada di baris {$seenCodes[$code]}).";
                } else {
                    $seenCodes[$code] = $row['row'];
                }
            }

            $rows[] = $row;
        }

        $this->classifyAgainstStore($rows, $mode, $actor);

        return ['rows' => $rows];
    }

    /**
     * Baca sheet pertama secara streaming. Mengembalikan baris data
     * ternormalisasi per key kolom, atau error level file.
     *
     * @return array<string, mixed>
     */
    private function readRows(string $path, string $extension): array
    {
        $extension = strtolower($extension);
        if (! in_array($extension, ['xlsx', 'csv'], true)) {
            return $this->fileError(
                'Format file tidak didukung. Gunakan file .xlsx atau .csv dari template import.',
            );
        }

        $tempCsv = null;
        try {
            if ($extension === 'csv') {
                [$path, $tempCsv] = $this->prepareCsv($path);
                $reader = new CsvReader(new CsvOptions(
                    SHOULD_PRESERVE_EMPTY_ROWS: true,
                    FIELD_DELIMITER: $this->sniffCsvDelimiter($path),
                ));
            } else {
                $reader = new XlsxReader(new XlsxOptions(
                    SHOULD_PRESERVE_EMPTY_ROWS: true,
                ));
            }

            $reader->open($path);

            try {
                $sheet = null;
                foreach ($reader->getSheetIterator() as $candidate) {
                    $sheet = $candidate;
                    break;
                }

                if ($sheet === null) {
                    return $this->fileError('File tidak memiliki sheet yang dapat dibaca.');
                }

                return $this->extractDataRows($sheet->getRowIterator());
            } finally {
                $reader->close();
            }
        } catch (Throwable) {
            return $this->fileError(
                'File tidak dapat dibaca. Pastikan file adalah .xlsx/.csv yang valid dan tidak terproteksi kata sandi.',
            );
        } finally {
            if ($tempCsv !== null && is_file($tempCsv)) {
                @unlink($tempCsv);
            }
        }
    }

    /**
     * @param  iterable<int, Row>  $rowIterator
     * @return array<string, mixed>
     */
    private function extractDataRows(iterable $rowIterator): array
    {
        $columnMap = null; // index kolom => key
        $headerRowNumber = null;
        $dataRows = [];

        foreach ($rowIterator as $rowNumber => $row) {
            $values = $row->toArray();

            if ($columnMap === null) {
                if ($this->isEmptyRow($values)) {
                    continue;
                }

                $mapped = [];
                foreach ($values as $index => $value) {
                    $key = ProductImportColumns::keyForHeader($value);
                    if ($key !== null) {
                        if (in_array($key, $mapped, true)) {
                            $label = ProductImportColumns::labelFor($key);

                            return $this->fileError("Kolom \"{$label}\" muncul lebih dari satu kali pada header.");
                        }
                        $mapped[$index] = $key;
                    }
                }

                if ($mapped === []) {
                    // Baris legenda/judul sebelum header: lewati, tapi batasi
                    // pencarian header pada 10 baris pertama.
                    if ($rowNumber >= 10) {
                        return $this->fileError(
                            'Header kolom tidak ditemukan. Gunakan template import barang dan jangan mengubah nama kolomnya.',
                        );
                    }

                    continue;
                }

                $mandatoryKeys = array_column(
                    array_filter(
                        ProductImportColumns::definitions(),
                        static fn (array $d): bool => $d['mandatory'],
                    ),
                    'key',
                );
                $missing = array_values(array_diff($mandatoryKeys, array_values($mapped)));
                if ($missing !== []) {
                    $labels = array_map(
                        static fn (string $key): string => ProductImportColumns::labelFor($key).'*',
                        $missing,
                    );

                    return $this->fileError(
                        'Kolom wajib tidak ditemukan pada header: '.implode(', ', $labels).'. Gunakan template import barang.',
                    );
                }

                $columnMap = $mapped;
                $headerRowNumber = $rowNumber;

                continue;
            }

            if ($this->isEmptyRow($values)) {
                // Jaga dari sheet raksasa berisi baris kosong tanpa akhir.
                if ($rowNumber - $headerRowNumber > self::MAX_ROWS + 5000) {
                    return $this->fileError($this->tooManyRowsMessage());
                }

                continue;
            }

            if (count($dataRows) >= self::MAX_ROWS) {
                return $this->fileError($this->tooManyRowsMessage());
            }

            $cells = [];
            foreach ($columnMap as $index => $key) {
                $cells[$key] = $values[$index] ?? null;
            }

            $dataRows[] = [
                'row_number' => $rowNumber,
                'cells' => $cells,
            ];
        }

        if ($columnMap === null) {
            return $this->fileError(
                'Header kolom tidak ditemukan. Gunakan template import barang dan jangan mengubah nama kolomnya.',
            );
        }

        if ($dataRows === []) {
            return $this->fileError('Tidak ada baris data barang di dalam file. Isi minimal satu baris di bawah header.');
        }

        return ['rows' => $dataRows];
    }

    private function tooManyRowsMessage(): string
    {
        return 'File melebihi batas '.number_format(self::MAX_ROWS, 0, ',', '.')
            .' baris data per import. Bagi file menjadi beberapa bagian.';
    }

    /**
     * @param  list<mixed>  $values
     */
    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $value) {
            if (! IndonesianNumberParser::isEmpty($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * CSV dari Excel Indonesia sering memakai pemisah titik koma dan
     * encoding Windows-1252. Normalisasi ke UTF-8 bila perlu.
     *
     * @return array{0: string, 1: ?string} [path dipakai, path temp untuk dihapus]
     */
    private function prepareCsv(string $path): array
    {
        $contents = (string) file_get_contents($path);
        if (mb_check_encoding($contents, 'UTF-8')) {
            return [$path, null];
        }

        $converted = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        $temp = tempnam(sys_get_temp_dir(), 'kelvin-import-');
        file_put_contents($temp, $converted);

        return [$temp, $temp];
    }

    private function sniffCsvDelimiter(string $path): string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return ',';
        }
        $firstLines = '';
        for ($i = 0; $i < 5 && ! feof($handle); $i++) {
            $firstLines .= (string) fgets($handle, 8192);
        }
        fclose($handle);

        return substr_count($firstLines, ';') > substr_count($firstLines, ',') ? ';' : ',';
    }

    /**
     * Validasi satu baris data. Status awal 'pending' bila lolos,
     * 'failed' bila ada pesan kesalahan, 'skipped' untuk baris contoh.
     *
     * @param  array<string, mixed>  $cells
     * @return array<string, mixed>
     */
    private function validateRow(int $rowNumber, array $cells): array
    {
        $messages = [];
        $warnings = [];

        $rawCode = $cells['item_code'] ?? null;
        $itemCode = IndonesianNumberParser::isEmpty($rawCode)
            ? null
            : Product::normalizeItemCode($this->cellToString($rawCode));
        if ($itemCode === null || $itemCode === '') {
            $messages[] = 'Kode Barang wajib diisi.';
            $itemCode = null;
        } elseif (mb_strlen($itemCode, 'UTF-8') > 64) {
            $messages[] = 'Kode Barang maksimal 64 karakter.';
        }

        $rawName = $cells['name'] ?? null;
        $name = IndonesianNumberParser::isEmpty($rawName)
            ? null
            : trim($this->cellToString($rawName));
        if ($name === null || $name === '') {
            $messages[] = 'Nama Barang wajib diisi.';
            $name = null;
        } elseif (mb_strlen($name, 'UTF-8') > 255) {
            $messages[] = 'Nama Barang maksimal 255 karakter.';
        }

        if ($itemCode === ProductImportColumns::EXAMPLE_ITEM_CODE
            && $name !== null
            && str_starts_with($name, 'Contoh:')) {
            return [
                'row' => $rowNumber,
                'item_code' => $itemCode,
                'name' => $name,
                'status' => 'skipped',
                'messages' => ['Baris contoh template dilewati.'],
                'warnings' => [],
                'data' => null,
                '_existing' => null,
            ];
        }

        $piecesPerBox = $this->validateInteger(
            $cells['pieces_per_box'] ?? null,
            'Isi per Box',
            required: true,
            min: 1,
            max: 1000000,
            messages: $messages,
        );

        $sellingPricePiece = $this->validateMoney(
            $cells['selling_price_piece'] ?? null,
            'Harga Jual per Pcs',
            required: true,
            messages: $messages,
        );

        $sellingPriceBox = $this->validateMoney(
            $cells['selling_price_box'] ?? null,
            'Harga Jual per Box',
            required: false,
            messages: $messages,
        );

        $latestCostPiece = $this->validateMoney(
            $cells['latest_cost_piece'] ?? null,
            'Harga Modal per Pcs',
            required: false,
            messages: $messages,
        );

        $initialStockBox = $this->validateInteger(
            $cells['initial_stock_box'] ?? null,
            'Stok Awal Box',
            required: false,
            min: 0,
            max: 1000000,
            messages: $messages,
        ) ?? 0;

        $initialStockPcs = $this->validateInteger(
            $cells['initial_stock_pcs'] ?? null,
            'Stok Awal Pcs',
            required: false,
            min: 0,
            max: 1000000,
            messages: $messages,
        ) ?? 0;

        $initialStockPieces = 0;
        if ($piecesPerBox !== null && ($initialStockBox > 0 || $initialStockPcs > 0)) {
            if ($initialStockBox > intdiv(1000000, $piecesPerBox)) {
                $messages[] = 'Total stok awal melebihi batas 1.000.000 pcs per barang.';
            } else {
                $initialStockPieces = $initialStockBox * $piecesPerBox + $initialStockPcs;
                if ($initialStockPieces > 1000000) {
                    $messages[] = 'Total stok awal melebihi batas 1.000.000 pcs per barang.';
                    $initialStockPieces = 0;
                }
            }
        }

        if ($initialStockPieces > 0 && $latestCostPiece === null
            && ! $this->hasMessageFor($messages, 'Harga Modal per Pcs')) {
            $messages[] = 'Harga Modal per Pcs wajib diisi bila Stok Awal diisi.';
        }

        $isActive = $this->validateStatus($cells['is_active'] ?? null, $messages);

        if ($latestCostPiece !== null && BelowCostEvaluator::isZero($latestCostPiece)) {
            $warnings[] = 'Harga modal nol; modal acuan akan tercatat Rp 0.';
        }

        if ($messages !== []) {
            return [
                'row' => $rowNumber,
                'item_code' => $itemCode,
                'name' => $name,
                'status' => 'failed',
                'messages' => $messages,
                'warnings' => $warnings,
                'data' => null,
                '_existing' => null,
            ];
        }

        $data = [
            'pieces_per_box' => $piecesPerBox,
            'selling_price_piece' => $sellingPricePiece,
            'selling_price_box' => $sellingPriceBox,
            'latest_cost_piece' => $latestCostPiece,
            'initial_stock_box' => $initialStockBox,
            'initial_stock_pcs' => $initialStockPcs,
            'initial_stock_pieces' => $initialStockPieces,
            'is_active' => $isActive,
        ];

        $belowCost = $this->belowCostWarning($data, existing: null);
        if ($belowCost !== null) {
            $warnings[] = $belowCost;
        }

        return [
            'row' => $rowNumber,
            'item_code' => $itemCode,
            'name' => $name,
            'status' => 'pending',
            'messages' => [],
            'warnings' => $warnings,
            'data' => $data,
            '_existing' => null,
        ];
    }

    /**
     * @param  list<string>  $messages
     */
    private function hasMessageFor(array $messages, string $label): bool
    {
        foreach ($messages as $message) {
            if (str_starts_with($message, $label)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $messages
     */
    private function validateInteger(
        mixed $value,
        string $label,
        bool $required,
        int $min,
        int $max,
        array &$messages,
    ): ?int {
        if (IndonesianNumberParser::isEmpty($value)) {
            if ($required) {
                $messages[] = "{$label} wajib diisi.";
            }

            return null;
        }

        $parsed = IndonesianNumberParser::parseInteger($value);
        if ($parsed === null) {
            $messages[] = "{$label} harus berupa bilangan bulat, misalnya 12.";

            return null;
        }

        if ($parsed < $min || $parsed > $max) {
            $messages[] = "{$label} harus antara ".number_format($min, 0, ',', '.')
                .' dan '.number_format($max, 0, ',', '.').'.';

            return null;
        }

        return $parsed;
    }

    /**
     * @param  list<string>  $messages
     */
    private function validateMoney(
        mixed $value,
        string $label,
        bool $required,
        array &$messages,
    ): ?string {
        if (IndonesianNumberParser::isEmpty($value)) {
            if ($required) {
                $messages[] = "{$label} wajib diisi.";
            }

            return null;
        }

        $parsed = IndonesianNumberParser::parse($value);
        if ($parsed === null) {
            $messages[] = "{$label} tidak dapat dibaca sebagai angka. Tulis misalnya 25000 atau 25.000.";

            return null;
        }

        $normalized = ProductNameMatcher::formatDecimal($parsed);
        if (bccomp($normalized, '999999999999.99', 2) > 0) {
            $messages[] = "{$label} terlalu besar.";

            return null;
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $messages
     */
    private function validateStatus(mixed $value, array &$messages): ?bool
    {
        if (IndonesianNumberParser::isEmpty($value)) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return match ((int) $value) {
                1 => true,
                0 => false,
                default => $this->invalidStatus($messages),
            };
        }

        $normalized = mb_strtolower(trim((string) $value), 'UTF-8');

        return match ($normalized) {
            'aktif', 'ya', 'y', 'true', '1' => true,
            'nonaktif', 'non-aktif', 'tidak', 'n', 'false', '0' => false,
            default => $this->invalidStatus($messages),
        };
    }

    /**
     * @param  list<string>  $messages
     */
    private function invalidStatus(array &$messages): ?bool
    {
        $messages[] = 'Status Aktif harus diisi Aktif atau Nonaktif.';

        return null;
    }

    private function cellToString(mixed $value): string
    {
        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    /**
     * Peringatan harga jual di bawah modal (tidak menggagalkan baris;
     * pratinjau + konfirmasi import adalah persetujuan admin).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     */
    private function belowCostWarning(array $data, ?array $existing): ?string
    {
        $cost = $data['latest_cost_piece']
            ?? ($existing['latest_cost_piece'] ?? null);
        if ($cost === null) {
            return null;
        }

        $priceBox = $data['selling_price_box']
            ?? ($existing['selling_price_box'] ?? null)
            ?? BelowCostEvaluator::multiplyDecimal(
                $data['selling_price_piece'],
                $data['pieces_per_box'],
            );

        $pieceBelow = bccomp($data['selling_price_piece'], $cost, 2) < 0;
        $boxCost = BelowCostEvaluator::multiplyDecimal($cost, $data['pieces_per_box']);
        $boxBelow = bccomp($priceBox, $boxCost, 2) < 0;

        if (! $pieceBelow && ! $boxBelow) {
            return null;
        }

        return 'Harga jual berada di bawah harga modal per pcs.';
    }

    /**
     * Klasifikasikan baris valid terhadap barang toko aktor:
     * ready_create / ready_update / skipped / failed.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function classifyAgainstStore(array &$rows, string $mode, User $actor): void
    {
        $codes = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'pending' && $row['item_code'] !== null) {
                $codes[] = $row['item_code'];
            }
        }

        $existingByCode = [];
        foreach (array_chunk(array_values(array_unique($codes)), 1000) as $chunk) {
            $products = Product::withoutGlobalScopes()
                ->withTrashed()
                ->where('store_id', $actor->store_id)
                ->whereIn('item_code', $chunk)
                ->get([
                    'id', 'item_code', 'name', 'pieces_per_box',
                    'selling_price_piece', 'selling_price_box',
                    'latest_cost_piece', 'has_stock_history',
                    'is_active', 'version', 'deleted_at',
                ]);

            foreach ($products as $product) {
                $existingByCode[$product->item_code] = [
                    'id' => $product->id,
                    'item_code' => $product->item_code,
                    'name' => $product->name,
                    'pieces_per_box' => (int) $product->pieces_per_box,
                    'selling_price_piece' => (string) $product->selling_price_piece,
                    'selling_price_box' => (string) $product->selling_price_box,
                    'latest_cost_piece' => $product->latest_cost_piece !== null
                        ? (string) $product->latest_cost_piece
                        : null,
                    'has_stock_history' => (bool) $product->has_stock_history,
                    'is_active' => (bool) $product->is_active,
                    'version' => (int) $product->version,
                    'deleted' => $product->deleted_at !== null,
                ];
            }
        }

        foreach ($rows as &$row) {
            if ($row['status'] !== 'pending') {
                continue;
            }

            $existing = $existingByCode[$row['item_code']] ?? null;
            $row['_existing'] = $existing;

            if ($existing === null) {
                $row['status'] = 'ready_create';

                continue;
            }

            if ($existing['deleted']) {
                $row['status'] = 'failed';
                $row['messages'][] = 'Kode barang sudah dipakai barang yang telah dihapus di toko ini. Gunakan kode lain.';

                continue;
            }

            if ($mode === ProductImport::MODE_SKIP_DUPLICATES) {
                $row['status'] = 'skipped';
                $row['messages'][] = 'Kode barang sudah ada di toko ini; baris dilewati (mode tambah saja).';
                if (($row['data']['initial_stock_pieces'] ?? 0) > 0) {
                    $row['warnings'][] = 'Stok awal pada baris ini tidak diterapkan karena barang sudah ada.';
                }

                continue;
            }

            // Mode perbarui.
            if (($row['data']['initial_stock_pieces'] ?? 0) > 0 && $existing['has_stock_history']) {
                $row['status'] = 'failed';
                $row['messages'][] = 'Barang sudah memiliki riwayat stok, stok awal tidak dapat diinput ulang. Kosongkan Stok Awal untuk memperbarui data barang saja.';

                continue;
            }

            $row['status'] = 'ready_update';
        }
        unset($row);
    }

    /**
     * Eksekusi baris siap per chunk. Bila satu chunk gagal (mis. balapan
     * kode unik), barisnya dicoba ulang satu per satu agar kegagalan
     * terisolasi per baris.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function executeRows(
        array &$rows,
        string $mode,
        ProductImport $import,
        string $fileName,
        User $actor,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        $readyIndexes = [];
        foreach ($rows as $index => $row) {
            if (in_array($row['status'], ['ready_create', 'ready_update'], true)) {
                $readyIndexes[] = $index;
            }
        }

        foreach (array_chunk($readyIndexes, self::CHUNK_SIZE) as $chunkNumber => $chunkIndexes) {
            try {
                $this->executeChunk(
                    $rows,
                    $chunkIndexes,
                    "import:{$import->id}:chunk:{$chunkNumber}",
                    $fileName,
                    $actor,
                    $ipAddress,
                    $userAgent,
                );
            } catch (Throwable) {
                foreach ($chunkIndexes as $index) {
                    if (! in_array($rows[$index]['status'], ['ready_create', 'ready_update'], true)) {
                        continue;
                    }

                    // Klasifikasi ulang satu baris terhadap keadaan terbaru.
                    $single = [$rows[$index]];
                    $single[0]['status'] = 'pending';
                    $single[0]['messages'] = [];
                    $this->classifyAgainstStore($single, $mode, $actor);
                    $rows[$index] = $single[0];

                    if (! in_array($rows[$index]['status'], ['ready_create', 'ready_update'], true)) {
                        continue;
                    }

                    try {
                        $this->executeChunk(
                            $rows,
                            [$index],
                            "import:{$import->id}:row:{$rows[$index]['row']}",
                            $fileName,
                            $actor,
                            $ipAddress,
                            $userAgent,
                        );
                    } catch (Throwable) {
                        $rows[$index]['status'] = 'failed';
                        $rows[$index]['messages'][] = 'Baris gagal disimpan karena konflik data. Periksa barang ini lalu coba import ulang barisnya.';
                    }
                }
            }
        }
    }

    /**
     * Satu chunk dalam satu transaksi: buat barang baru (bulk), perbarui
     * barang lama, catat modal tanpa stok, lalu stok awal satu dokumen
     * penerimaan resmi untuk seluruh chunk.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $indexes
     */
    private function executeChunk(
        array &$rows,
        array $indexes,
        string $receiptIdempotencyKey,
        string $fileName,
        User $actor,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        DB::transaction(function () use (
            &$rows,
            $indexes,
            $receiptIdempotencyKey,
            $fileName,
            $actor,
            $ipAddress,
            $userAgent,
        ): void {
            $now = now();
            $productsByRowIndex = [];

            // --- Barang baru (bulk insert) ---
            $createIndexes = array_values(array_filter(
                $indexes,
                static fn (int $i): bool => $rows[$i]['status'] === 'ready_create',
            ));

            if ($createIndexes !== []) {
                $insertRows = [];
                foreach ($createIndexes as $index) {
                    $row = $rows[$index];
                    $data = $row['data'];
                    $hasInitialStock = $data['initial_stock_pieces'] > 0;

                    $insertRows[] = [
                        'store_id' => $actor->store_id,
                        'item_code' => $row['item_code'],
                        'name' => $row['name'],
                        'normalized_name' => Product::normalizeName($row['name']),
                        'pieces_per_box' => $data['pieces_per_box'],
                        'selling_price_piece' => $data['selling_price_piece'],
                        'selling_price_box' => $data['selling_price_box']
                            ?? BelowCostEvaluator::multiplyDecimal(
                                $data['selling_price_piece'],
                                $data['pieces_per_box'],
                            ),
                        'sellable_stock' => 0,
                        // Bila ada stok awal, modal ditetapkan jalur penerimaan.
                        'latest_cost_piece' => $hasInitialStock ? null : $data['latest_cost_piece'],
                        'has_stock_history' => false,
                        'is_active' => $data['is_active'] ?? true,
                        'version' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('products')->insert($insertRows);

                $created = Product::withoutGlobalScopes()
                    ->where('store_id', $actor->store_id)
                    ->whereIn('item_code', array_column($insertRows, 'item_code'))
                    ->get()
                    ->keyBy('item_code');

                $auditRows = [];
                $costHistoryRows = [];
                foreach ($createIndexes as $index) {
                    $row = $rows[$index];
                    $product = $created->get($row['item_code']);
                    $productsByRowIndex[$index] = $product;

                    $auditRows[] = $this->auditRow(
                        $actor,
                        $product->id,
                        'product.created',
                        ['after' => [
                            'item_code' => $product->item_code,
                            'name' => $product->name,
                            'pieces_per_box' => (int) $product->pieces_per_box,
                            'selling_price_piece' => (string) $product->selling_price_piece,
                            'selling_price_box' => (string) $product->selling_price_box,
                            'latest_cost_piece' => $row['data']['latest_cost_piece'],
                            'is_active' => (bool) $product->is_active,
                            'version' => 1,
                        ], 'source' => 'product_import', 'file_name' => $fileName],
                        $ipAddress,
                        $userAgent,
                        $now,
                    );

                    if ($row['data']['initial_stock_pieces'] === 0
                        && $row['data']['latest_cost_piece'] !== null) {
                        $costHistoryRows[] = [
                            'store_id' => $actor->store_id,
                            'product_id' => $product->id,
                            'cost_before' => null,
                            'cost_after' => $row['data']['latest_cost_piece'],
                            'change_source' => ProductCostHistory::SOURCE_MANUAL_ADJUSTMENT,
                            'reference_type' => null,
                            'reference_id' => null,
                            'reason' => 'Penetapan modal acuan awal dari import Excel ('.$fileName.')',
                            'actor_id' => $actor->id,
                            'created_at' => $now,
                        ];
                    }
                }

                if ($auditRows !== []) {
                    DB::table('audit_logs')->insert($auditRows);
                }
                if ($costHistoryRows !== []) {
                    DB::table('product_cost_histories')->insert($costHistoryRows);
                }
            }

            // --- Barang lama (mode perbarui) ---
            $updateIndexes = array_values(array_filter(
                $indexes,
                static fn (int $i): bool => $rows[$i]['status'] === 'ready_update',
            ));

            if ($updateIndexes !== []) {
                $ids = array_map(
                    static fn (int $i): int => (int) $rows[$i]['_existing']['id'],
                    $updateIndexes,
                );
                $locked = Product::withoutGlobalScopes()
                    ->where('store_id', $actor->store_id)
                    ->whereIn('id', $ids)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $auditRows = [];
                $costHistoryRows = [];

                foreach ($updateIndexes as $index) {
                    $row = $rows[$index];
                    $data = $row['data'];
                    /** @var Product $product */
                    $product = $locked->get((int) $row['_existing']['id']);
                    $productsByRowIndex[$index] = $product;

                    $before = [];
                    $after = [];
                    $assign = function (string $field, mixed $newValue) use ($product, &$before, &$after): void {
                        $oldValue = $product->getAttribute($field);
                        $oldComparable = is_bool($oldValue) ? $oldValue : (string) $oldValue;
                        $newComparable = is_bool($newValue) ? $newValue : (string) $newValue;
                        if ($oldComparable !== $newComparable) {
                            $before[$field] = is_bool($oldValue) ? $oldValue : (is_int($oldValue) ? $oldValue : (string) $oldValue);
                            $after[$field] = $newValue;
                            $product->setAttribute($field, $newValue);
                        }
                    };

                    $assign('name', $row['name']);
                    $product->normalized_name = Product::normalizeName($row['name']);
                    $assign('pieces_per_box', $data['pieces_per_box']);
                    $assign('selling_price_piece', $data['selling_price_piece']);
                    if ($data['selling_price_box'] !== null) {
                        $assign('selling_price_box', $data['selling_price_box']);
                    }
                    if ($data['is_active'] !== null) {
                        $assign('is_active', $data['is_active']);
                    }

                    // Modal tanpa stok awal: jalur penyesuaian modal resmi.
                    // Dengan stok awal, modal ditetapkan dokumen penerimaan.
                    if ($data['initial_stock_pieces'] === 0 && $data['latest_cost_piece'] !== null) {
                        $costBefore = $product->latest_cost_piece !== null
                            ? (string) $product->latest_cost_piece
                            : null;
                        if ($costBefore !== $data['latest_cost_piece']) {
                            $before['latest_cost_piece'] = $costBefore;
                            $after['latest_cost_piece'] = $data['latest_cost_piece'];
                            $product->latest_cost_piece = $data['latest_cost_piece'];

                            $costHistoryRows[] = [
                                'store_id' => $actor->store_id,
                                'product_id' => $product->id,
                                'cost_before' => $costBefore,
                                'cost_after' => $data['latest_cost_piece'],
                                'change_source' => ProductCostHistory::SOURCE_MANUAL_ADJUSTMENT,
                                'reference_type' => null,
                                'reference_id' => null,
                                'reason' => 'Pembaruan modal acuan dari import Excel ('.$fileName.')',
                                'actor_id' => $actor->id,
                                'created_at' => $now,
                            ];
                        }
                    }

                    if ($after !== []) {
                        $product->version = ((int) $product->version) + 1;
                        $product->save();

                        $auditRows[] = $this->auditRow(
                            $actor,
                            $product->id,
                            'product.updated',
                            [
                                'before' => $before,
                                'after' => $after,
                                'source' => 'product_import',
                                'file_name' => $fileName,
                            ],
                            $ipAddress,
                            $userAgent,
                            $now,
                        );
                    }
                }

                if ($auditRows !== []) {
                    DB::table('audit_logs')->insert($auditRows);
                }
                if ($costHistoryRows !== []) {
                    DB::table('product_cost_histories')->insert($costHistoryRows);
                }
            }

            // --- Stok awal lewat jalur penerimaan resmi ---
            $stockIndexes = array_values(array_filter(
                $indexes,
                static fn (int $i): bool => ($rows[$i]['data']['initial_stock_pieces'] ?? 0) > 0,
            ));

            if ($stockIndexes !== []) {
                $alreadyPosted = StockReceipt::withoutGlobalScopes()
                    ->where('store_id', $actor->store_id)
                    ->where('idempotency_key', $receiptIdempotencyKey)
                    ->exists();

                if (! $alreadyPosted) {
                    $items = [];
                    $products = collect();
                    foreach ($stockIndexes as $index) {
                        $row = $rows[$index];
                        $data = $row['data'];
                        /** @var Product $product */
                        $product = $productsByRowIndex[$index];

                        // Pertahankan satuan box bila stok murni per box,
                        // selain itu total pcs (box + pcs gabungan).
                        if ($data['initial_stock_pcs'] === 0 && $data['initial_stock_box'] > 0) {
                            $quantity = $data['initial_stock_box'];
                            $unit = StockReceiptItem::UNIT_BOX;
                        } else {
                            $quantity = $data['initial_stock_pieces'];
                            $unit = StockReceiptItem::UNIT_PCS;
                        }

                        $items[] = [
                            'product_id' => $product->id,
                            'input_quantity' => $quantity,
                            'input_unit' => $unit,
                            'expected_pieces_per_box' => $data['pieces_per_box'],
                            'unit_cost_piece' => $data['latest_cost_piece'],
                            'set_as_latest_cost' => true,
                        ];
                        $products->put($product->id, $product);
                    }

                    $this->receiptService->createReceiptForLockedProducts(
                        type: StockReceipt::TYPE_INITIAL_STOCK,
                        idempotencyKey: $receiptIdempotencyKey,
                        payloadHash: hash('sha256', (string) json_encode($items)),
                        normalizedItems: $items,
                        products: $products,
                        notes: 'Stok awal dari import Excel ('.$fileName.')',
                        actor: $actor,
                        ipAddress: $ipAddress,
                        userAgent: $userAgent,
                        broadcastPerProduct: false,
                    );
                }
            }

            foreach ($indexes as $index) {
                $rows[$index]['status'] = $rows[$index]['status'] === 'ready_create'
                    ? 'created'
                    : 'updated';
                $rows[$index]['messages'] = [
                    $rows[$index]['status'] === 'created'
                        ? 'Barang berhasil dibuat.'
                        : 'Barang berhasil diperbarui.',
                ];
                if (($rows[$index]['data']['initial_stock_pieces'] ?? 0) > 0) {
                    $rows[$index]['messages'][] = 'Stok awal '
                        .number_format($rows[$index]['data']['initial_stock_pieces'], 0, ',', '.')
                        .' pcs tercatat sebagai penerimaan stok awal.';
                }
            }
        });
    }

    /**
     * Satu event invalidasi realtime untuk seluruh import (bukan per
     * barang). Perangkat yang sedang membuka daftar barang akan memuat
     * ulang bila barang acuan tampil di halamannya; perangkat pengimpor
     * selalu memuat ulang setelah laporan tampil.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function broadcastImportSummary(array $rows, User $actor): void
    {
        foreach ($rows as $row) {
            if (! in_array($row['status'], ['created', 'updated'], true)) {
                continue;
            }

            $product = Product::withoutGlobalScopes()
                ->where('store_id', $actor->store_id)
                ->where('item_code', $row['item_code'])
                ->first(['id', 'inventory_revision']);

            if ($product !== null) {
                InventoryBroadcaster::dispatchAfterCommit(
                    $product->id,
                    (int) $product->inventory_revision,
                    'product_import',
                    (int) $actor->store_id,
                );
            }

            return;
        }
    }

    /**
     * Notifikasi hasil import untuk admin toko, termasuk pelaku
     * (hasil kerjanya sendiri). Dedupe per sesi import sehingga
     * klik ganda/retry dengan key yang sama tidak menggandakan.
     *
     * @param  array<string, mixed>  $summary
     */
    private function notifyImportFinished(ProductImport $import, array $summary, string $fileName, User $actor): void
    {
        $failed = (int) ($summary['failed'] ?? 0);
        $partial = $failed > 0;

        $this->notifications->notifyAdmins(
            storeId: (int) $actor->store_id,
            exceptUserId: null,
            type: $partial ? 'import.partial' : 'import.completed',
            title: $partial ? 'Import barang selesai sebagian' : 'Import barang selesai',
            body: "Import {$fileName} oleh {$actor->name}: {$summary['create']} barang baru, "
                ."{$summary['update']} diperbarui, {$summary['skipped']} dilewati, {$failed} gagal "
                ."dari {$summary['total_rows']} baris.",
            targetType: 'product_import',
            targetId: (int) $import->id,
            targetPath: '/admin/barang/import',
            dedupeKey: "product_import:{$import->id}:finished",
        );
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function auditRow(
        User $actor,
        int $productId,
        string $action,
        array $changes,
        ?string $ipAddress,
        ?string $userAgent,
        mixed $now,
    ): array {
        return [
            'store_id' => $actor->store_id,
            'actor_id' => $actor->id,
            'target_type' => 'product',
            'entity_id' => $productId,
            'action' => $action,
            'changes' => json_encode($changes),
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'created_at' => $now,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function summarize(array $rows, bool $executed = false): array
    {
        $summary = [
            'total_rows' => count($rows),
            'create' => 0,
            'update' => 0,
            'skipped' => 0,
            'failed' => 0,
            'initial_stock_rows' => 0,
            'initial_stock_pieces' => 0,
        ];

        foreach ($rows as $row) {
            match ($row['status']) {
                'ready_create', 'created' => $summary['create']++,
                'ready_update', 'updated' => $summary['update']++,
                'skipped' => $summary['skipped']++,
                default => $summary['failed']++,
            };

            $isCounted = $executed
                ? in_array($row['status'], ['created', 'updated'], true)
                : in_array($row['status'], ['ready_create', 'ready_update'], true);

            if ($isCounted && ($row['data']['initial_stock_pieces'] ?? 0) > 0) {
                $summary['initial_stock_rows']++;
                $summary['initial_stock_pieces'] += $row['data']['initial_stock_pieces'];
            }
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        return [
            'row' => $row['row'],
            'item_code' => $row['item_code'],
            'name' => $row['name'],
            'status' => $row['status'],
            'messages' => $row['messages'],
            'warnings' => $row['warnings'],
            'data' => $row['data'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fileError(string $message): array
    {
        return ['error' => [
            'code' => 'IMPORT_FILE_INVALID',
            'message' => $message,
            'status' => 422,
            'details' => [],
        ]];
    }
}
