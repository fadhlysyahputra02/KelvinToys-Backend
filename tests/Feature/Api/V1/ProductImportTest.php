<?php

namespace Tests\Feature\Api\V1;

use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\ProductImport;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;
use ZipArchive;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $adminA;

    private User $adminB;

    private string $tokenA;

    private string $tokenB;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeA->update(['name' => 'Toko A']);
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);

        $this->adminA = User::factory()->administrator()->inStore($this->storeA)->create();
        $this->adminB = User::factory()->administrator()->inStore($this->storeB)->create();
        $this->tokenA = $this->adminA->createToken('a')->plainTextToken;
        $this->tokenB = $this->adminB->createToken('b')->plainTextToken;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token)->withHeader('Accept', 'application/json');
    }

    /**
     * @param  list<list<mixed>>  $rows  baris termasuk header
     */
    private function makeXlsx(array $rows, string $name = 'import.xlsx'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kelvin-test-').'.xlsx';
        $this->tempFiles[] = $path;

        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return new UploadedFile(
            $path,
            $name,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    private function makeCsv(string $contents, string $name = 'import.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kelvin-test-').'.csv';
        $this->tempFiles[] = $path;
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    /**
     * @return list<string>
     */
    private function header(): array
    {
        return [
            'Kode Barang*', 'Nama Barang*', 'Isi per Box*', 'Harga Jual per Pcs*',
            'Harga Jual per Box', 'Harga Modal per Pcs', 'Stok Awal Box',
            'Stok Awal Pcs', 'Status Aktif',
        ];
    }

    private function importFile(string $token, UploadedFile $file, string $mode = 'skip_duplicates', string $key = 'import-key-0001')
    {
        return $this->as($token)->post('/api/v1/admin/products/import', [
            'file' => $file,
            'mode' => $mode,
            'idempotency_key' => $key,
        ]);
    }

    private function previewFile(string $token, UploadedFile $file, string $mode = 'skip_duplicates')
    {
        return $this->as($token)->post('/api/v1/admin/products/import/preview', [
            'file' => $file,
            'mode' => $mode,
        ]);
    }

    private function createProduct(Store $store, string $code, array $overrides = []): Product
    {
        $product = new Product;
        $product->forceFill(array_merge([
            'store_id' => $store->id,
            'item_code' => $code,
            'name' => 'Barang '.$code,
            'normalized_name' => Product::normalizeName('Barang '.$code),
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '110000.00',
            'sellable_stock' => 0,
            'latest_cost_piece' => null,
            'has_stock_history' => false,
            'is_active' => true,
            'version' => 1,
        ], $overrides));
        $product->save();

        return $product;
    }

    public function test_template_download_has_orange_header_mandatory_marks_example_and_freeze(): void
    {
        $response = $this->as($this->tokenA)
            ->get('/api/v1/admin/products/import/template')
            ->assertOk();

        $this->assertStringContainsString(
            'template-import-barang-kelvintoys.xlsx',
            (string) $response->headers->get('Content-Disposition'),
        );

        // Body harus berisi bytes xlsx sungguhan (aplikasi web membaca
        // bytes lewat XHR; body kosong membuat simpan file gagal).
        $contents = $response->getContent();
        $this->assertNotSame('', $contents);
        $this->assertStringStartsWith('PK', $contents);
        $this->assertSame(
            (string) strlen($contents),
            (string) $response->headers->get('Content-Length'),
        );

        $path = tempnam(sys_get_temp_dir(), 'kelvin-template-').'.xlsx';
        $this->tempFiles[] = $path;
        file_put_contents($path, $contents);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $zip->close();

        $this->assertStringContainsString('state="frozen"', $sheet);
        $this->assertStringContainsString('EA580C', $styles);

        // Template yang diunduh bisa langsung dipratinjau: baris contoh
        // dilewati, tidak ada baris gagal.
        $upload = new UploadedFile($path, 'template-import-barang-kelvintoys.xlsx', null, null, true);
        $preview = $this->previewFile($this->tokenA, $upload)->assertOk();

        $preview->assertJsonPath('data.summary.total_rows', 1);
        $preview->assertJsonPath('data.summary.skipped', 1);
        $preview->assertJsonPath('data.summary.failed', 0);
        $preview->assertJsonPath('data.rows.0.item_code', 'CONTOH-001');
        $preview->assertJsonPath('data.rows.0.row', 3);
    }

    public function test_template_with_octet_stream_accept_like_web_app(): void
    {
        // Aplikasi web mengunduh template dengan
        // Accept: application/octet-stream dan responseType bytes.
        $this->as($this->tokenA)
            ->withHeader('Accept', 'application/octet-stream')
            ->get('/api/v1/admin/products/import/template')
            ->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            );
    }

    public function test_template_unauthenticated_with_octet_stream_accept_returns_401_json_not_500(): void
    {
        // Regresi: Accept non-JSON + belum login dulu melempar
        // RouteNotFoundException "Route [login] not defined" (500)
        // karena middleware auth mencoba redirect ke halaman login web
        // yang tidak ada.
        $this->withHeader('Accept', 'application/octet-stream')
            ->get('/api/v1/admin/products/import/template')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_import_creates_products_with_initial_stock_cost_and_history(): void
    {
        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Boneka Beruang', 12, 25000, 270000, 15000, 2, 3, 'Aktif'],
            ['BNK-002', 'Boneka Kucing', 6, 10000, null, 6000, null, null, 'Nonaktif'],
        ]);

        $response = $this->importFile($this->tokenA, $file)->assertOk();
        $response->assertJsonPath('data.summary.create', 2);
        $response->assertJsonPath('data.summary.failed', 0);
        $response->assertJsonPath('data.summary.initial_stock_pieces', 27);
        $response->assertJsonPath('data.rows.0.status', 'created');

        $product = Product::withoutGlobalScopes()
            ->where('store_id', $this->storeA->id)
            ->where('item_code', 'BNK-001')
            ->firstOrFail();

        $this->assertSame(27, (int) $product->sellable_stock);
        $this->assertSame('15000.00', (string) $product->latest_cost_piece);
        $this->assertTrue((bool) $product->has_stock_history);

        $receipt = StockReceipt::withoutGlobalScopes()
            ->where('store_id', $this->storeA->id)
            ->firstOrFail();
        $this->assertSame(StockReceipt::TYPE_INITIAL_STOCK, $receipt->type);
        $this->assertSame($this->adminA->id, (int) $receipt->created_by);
        $this->assertDatabaseHas('stock_receipt_items', [
            'stock_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'total_pieces' => 27,
            'unit_cost_piece' => '15000.00',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'movement_type' => StockReceipt::TYPE_INITIAL_STOCK,
            'quantity_delta' => 27,
            'balance_after' => 27,
        ]);
        $this->assertDatabaseHas('product_cost_histories', [
            'product_id' => $product->id,
            'cost_after' => '15000.00',
            'change_source' => StockReceipt::TYPE_INITIAL_STOCK,
        ]);

        // Tanpa stok awal: modal tetap tercatat, harga box kosong dihitung,
        // status nonaktif diterapkan.
        $second = Product::withoutGlobalScopes()
            ->where('store_id', $this->storeA->id)
            ->where('item_code', 'BNK-002')
            ->firstOrFail();
        $this->assertSame(0, (int) $second->sellable_stock);
        $this->assertFalse((bool) $second->has_stock_history);
        $this->assertSame('6000.00', (string) $second->latest_cost_piece);
        $this->assertSame('60000.00', (string) $second->selling_price_box);
        $this->assertFalse((bool) $second->is_active);
        $this->assertDatabaseHas('product_cost_histories', [
            'product_id' => $second->id,
            'cost_after' => '6000.00',
            'change_source' => ProductCostHistory::SOURCE_MANUAL_ADJUSTMENT,
        ]);
    }

    public function test_invalid_rows_report_excel_row_number_and_reason_without_failing_file(): void
    {
        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Boneka Beruang', 12, 25000, null, null, null, null, 'Aktif'],
            ['', 'Tanpa Kode', 12, 25000, null, null, null, null, 'Aktif'],
            ['BNK-003', '', 'abc', 'mahal', null, null, 2, null, 'Kadang'],
            ['BNK-004', 'Stok Tanpa Modal', 12, 25000, null, null, 1, null, 'Aktif'],
            ['BNK-001', 'Duplikat Dalam File', 12, 25000, null, null, null, null, 'Aktif'],
        ]);

        $response = $this->importFile($this->tokenA, $file)->assertOk();
        $response->assertJsonPath('data.summary.create', 1);
        $response->assertJsonPath('data.summary.failed', 4);

        $rows = collect($response->json('data.rows'))->keyBy('row');
        $this->assertSame('created', $rows[2]['status']);
        $this->assertSame('failed', $rows[3]['status']);
        $this->assertStringContainsString('Kode Barang wajib diisi', implode(' ', $rows[3]['messages']));
        $this->assertStringContainsString('Nama Barang wajib diisi', implode(' ', $rows[4]['messages']));
        $this->assertStringContainsString('Isi per Box', implode(' ', $rows[4]['messages']));
        $this->assertStringContainsString('Harga Modal per Pcs wajib diisi', implode(' ', $rows[5]['messages']));
        $this->assertStringContainsString('duplikat di dalam file', implode(' ', $rows[6]['messages']));

        $this->assertSame(1, Product::withoutGlobalScopes()->where('store_id', $this->storeA->id)->count());
    }

    public function test_indonesian_thousand_format_prices_are_accepted(): void
    {
        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Boneka Sultan', '12', '5.000.000', '55.000.000', 'Rp 3.000.000', '1', '0', 'Aktif'],
            ['BNK-002', 'Boneka Kecil', 6, '15.000,50', null, '7.500', null, null, 'Aktif'],
        ]);

        $this->importFile($this->tokenA, $file)->assertOk()
            ->assertJsonPath('data.summary.create', 2)
            ->assertJsonPath('data.summary.failed', 0);

        $product = Product::withoutGlobalScopes()->where('item_code', 'BNK-001')->firstOrFail();
        $this->assertSame('5000000.00', (string) $product->selling_price_piece);
        $this->assertSame('55000000.00', (string) $product->selling_price_box);
        $this->assertSame('3000000.00', (string) $product->latest_cost_piece);
        $this->assertSame(12, (int) $product->sellable_stock);

        $second = Product::withoutGlobalScopes()->where('item_code', 'BNK-002')->firstOrFail();
        $this->assertSame('15000.50', (string) $second->selling_price_piece);
    }

    public function test_skip_mode_skips_existing_and_update_mode_updates(): void
    {
        $existing = $this->createProduct($this->storeA, 'BNK-001');

        $rows = [
            $this->header(),
            ['BNK-001', 'Boneka Beruang Baru', 24, 30000, null, 18000, null, null, 'Nonaktif'],
            ['BNK-002', 'Barang Baru', 6, 10000, null, null, null, null, 'Aktif'],
        ];

        $skip = $this->importFile($this->tokenA, $this->makeXlsx($rows), 'skip_duplicates', 'key-skip-0001')
            ->assertOk();
        $skip->assertJsonPath('data.summary.create', 1);
        $skip->assertJsonPath('data.summary.skipped', 1);
        $this->assertSame('Barang BNK-001', $existing->fresh()->name);

        $update = $this->importFile($this->tokenA, $this->makeXlsx($rows), 'update_existing', 'key-update-01')
            ->assertOk();
        // BNK-001 diperbarui; BNK-002 yang tadi dibuat kini juga diperbarui.
        $update->assertJsonPath('data.summary.update', 2);
        $update->assertJsonPath('data.summary.skipped', 0);

        $fresh = $existing->fresh();
        $this->assertSame('Boneka Beruang Baru', $fresh->name);
        $this->assertSame(24, (int) $fresh->pieces_per_box);
        $this->assertSame('30000.00', (string) $fresh->selling_price_piece);
        // Harga box kosong pada mode update tidak mengubah data lama.
        $this->assertSame('110000.00', (string) $fresh->selling_price_box);
        $this->assertSame('18000.00', (string) $fresh->latest_cost_piece);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertSame(2, (int) $fresh->version);
    }

    public function test_import_is_bound_to_actor_store(): void
    {
        $productB = $this->createProduct($this->storeB, 'BNK-001', ['name' => 'Milik Toko B']);

        $rows = [
            $this->header(),
            ['BNK-001', 'Milik Toko A', 12, 25000, null, 15000, 1, 0, 'Aktif'],
        ];

        // Kode sama di toko lain tidak dianggap duplikat untuk toko A.
        $preview = $this->previewFile($this->tokenA, $this->makeXlsx($rows), 'update_existing')->assertOk();
        $preview->assertJsonPath('data.rows.0.status', 'ready_create');

        $this->importFile($this->tokenA, $this->makeXlsx($rows), 'update_existing')->assertOk()
            ->assertJsonPath('data.summary.create', 1);

        $productA = Product::withoutGlobalScopes()
            ->where('store_id', $this->storeA->id)
            ->where('item_code', 'BNK-001')
            ->firstOrFail();
        $this->assertSame(12, (int) $productA->sellable_stock);

        // Barang toko B tidak tersentuh.
        $freshB = $productB->fresh();
        $this->assertSame('Milik Toko B', $freshB->name);
        $this->assertSame(0, (int) $freshB->sellable_stock);
        $this->assertSame(
            0,
            StockReceipt::withoutGlobalScopes()->where('store_id', $this->storeB->id)->count(),
        );
    }

    public function test_initial_stock_rejected_for_product_with_stock_history_in_update_mode(): void
    {
        $existing = $this->createProduct($this->storeA, 'BNK-001', [
            'sellable_stock' => 5,
            'has_stock_history' => true,
            'latest_cost_piece' => '9000.00',
        ]);

        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Nama Berubah', 12, 25000, null, 15000, 2, 0, 'Aktif'],
        ]);

        $response = $this->importFile($this->tokenA, $file, 'update_existing')->assertOk();
        $response->assertJsonPath('data.summary.failed', 1);
        $this->assertStringContainsString(
            'riwayat stok',
            implode(' ', $response->json('data.rows.0.messages')),
        );

        // Seluruh baris gagal: data lama tidak berubah, stok tidak bertambah.
        $fresh = $existing->fresh();
        $this->assertSame('Barang BNK-001', $fresh->name);
        $this->assertSame(5, (int) $fresh->sellable_stock);
        $this->assertSame(0, StockReceipt::withoutGlobalScopes()->count());
    }

    public function test_initial_stock_allowed_for_existing_product_without_history_in_update_mode(): void
    {
        $existing = $this->createProduct($this->storeA, 'BNK-001');

        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Barang BNK-001', 12, 10000, 110000, 7000, 0, 30, 'Aktif'],
        ]);

        $this->importFile($this->tokenA, $file, 'update_existing')->assertOk()
            ->assertJsonPath('data.summary.update', 1);

        $fresh = $existing->fresh();
        $this->assertSame(30, (int) $fresh->sellable_stock);
        $this->assertTrue((bool) $fresh->has_stock_history);
        $this->assertSame('7000.00', (string) $fresh->latest_cost_piece);
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->count());
    }

    public function test_idempotent_replay_does_not_double_create_or_stock(): void
    {
        $rows = [
            $this->header(),
            ['BNK-001', 'Boneka Beruang', 12, 25000, null, 15000, 2, 0, 'Aktif'],
        ];

        $first = $this->importFile($this->tokenA, $this->makeXlsx($rows), 'skip_duplicates', 'key-replay-01')
            ->assertOk();
        $first->assertJsonPath('data.idempotent_replay', false);

        $second = $this->importFile($this->tokenA, $this->makeXlsx($rows), 'skip_duplicates', 'key-replay-01')
            ->assertOk();
        $second->assertJsonPath('data.idempotent_replay', true);
        $second->assertJsonPath('data.import_id', $first->json('data.import_id'));
        $second->assertJsonPath('data.summary.create', 1);

        $this->assertSame(1, Product::withoutGlobalScopes()->count());
        $this->assertSame(24, (int) Product::withoutGlobalScopes()->firstOrFail()->sellable_stock);
        $this->assertSame(1, ProductImport::withoutGlobalScopes()->count());

        // Key sama, file berbeda -> konflik.
        $other = $this->makeXlsx([
            $this->header(),
            ['BNK-999', 'Barang Lain', 12, 25000, null, null, null, null, 'Aktif'],
        ]);
        $this->importFile($this->tokenA, $other, 'skip_duplicates', 'key-replay-01')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_csv_with_semicolon_delimiter_is_supported(): void
    {
        $csv = implode("\n", [
            'Kode Barang*;Nama Barang*;Isi per Box*;Harga Jual per Pcs*;Harga Jual per Box;Harga Modal per Pcs;Stok Awal Box;Stok Awal Pcs;Status Aktif',
            'BNK-001;Boneka Beruang;12;25.000;;15.000;1;0;Aktif',
        ]);

        $this->importFile($this->tokenA, $this->makeCsv($csv))->assertOk()
            ->assertJsonPath('data.summary.create', 1);

        $product = Product::withoutGlobalScopes()->where('item_code', 'BNK-001')->firstOrFail();
        $this->assertSame('25000.00', (string) $product->selling_price_piece);
        $this->assertSame(12, (int) $product->sellable_stock);
    }

    public function test_file_level_errors_and_role_guard(): void
    {
        // Header tanpa kolom wajib.
        $badHeader = $this->makeXlsx([
            ['Kode Barang*', 'Nama Barang*'],
            ['BNK-001', 'Boneka'],
        ]);
        $this->previewFile($this->tokenA, $badHeader)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IMPORT_FILE_INVALID');

        // Ekstensi lama .xls ditolak dengan pesan jelas.
        $xls = $this->makeXlsx([$this->header(), ['BNK-001', 'Boneka', 12, 1000, null, null, null, null, 'Aktif']], 'lama.xls');
        $this->previewFile($this->tokenA, $xls)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IMPORT_FILE_INVALID');

        // Sales tidak boleh import.
        $sales = User::factory()->sales()->inStore($this->storeA)->create();
        $salesToken = $sales->createToken('s')->plainTextToken;
        $file = $this->makeXlsx([$this->header(), ['BNK-001', 'Boneka', 12, 1000, null, null, null, null, 'Aktif']]);
        $this->previewFile($salesToken, $file)->assertStatus(403);
        $this->as($salesToken)->get('/api/v1/admin/products/import/template')->assertStatus(403);
    }

    public function test_soft_deleted_code_is_reported_as_failed(): void
    {
        $deleted = $this->createProduct($this->storeA, 'BNK-001');
        $deleted->delete();

        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Boneka Baru', 12, 25000, null, null, null, null, 'Aktif'],
        ]);

        $response = $this->importFile($this->tokenA, $file, 'update_existing')->assertOk();
        $response->assertJsonPath('data.summary.failed', 1);
        $this->assertStringContainsString('dihapus', implode(' ', $response->json('data.rows.0.messages')));
    }

    public function test_preview_does_not_write_anything(): void
    {
        $this->createProduct($this->storeA, 'BNK-001');

        $file = $this->makeXlsx([
            $this->header(),
            ['BNK-001', 'Sudah Ada', 12, 25000, null, 15000, 1, 0, 'Aktif'],
            ['BNK-002', 'Baru', 12, 25000, null, 15000, 1, 0, 'Aktif'],
        ]);

        $preview = $this->previewFile($this->tokenA, $file)->assertOk();
        $preview->assertJsonPath('data.summary.create', 1);
        $preview->assertJsonPath('data.summary.skipped', 1);
        $preview->assertJsonPath('data.rows.1.status', 'ready_create');

        $this->assertSame(1, Product::withoutGlobalScopes()->count());
        $this->assertSame(0, StockReceipt::withoutGlobalScopes()->count());
        $this->assertSame(0, ProductImport::withoutGlobalScopes()->count());
    }

    public function test_two_thousand_rows_import_completes_within_reasonable_time(): void
    {
        $rows = [$this->header()];
        for ($i = 1; $i <= 2000; $i++) {
            $rows[] = [
                sprintf('IMP-%05d', $i),
                'Barang Import '.$i,
                12,
                10000 + $i,
                null,
                6000,
                1,
                0,
                'Aktif',
            ];
        }

        $start = microtime(true);
        $response = $this->importFile($this->tokenA, $this->makeXlsx($rows, 'besar.xlsx'), 'skip_duplicates', 'key-besar-001')
            ->assertOk();
        $elapsed = microtime(true) - $start;

        $response->assertJsonPath('data.summary.create', 2000);
        $response->assertJsonPath('data.summary.failed', 0);
        $response->assertJsonPath('data.summary.initial_stock_pieces', 24000);

        $this->assertSame(2000, Product::withoutGlobalScopes()->where('store_id', $this->storeA->id)->count());
        $this->assertSame(24000, (int) Product::withoutGlobalScopes()->sum('sellable_stock'));
        // Batas wajar di mesin tes; di VPS kecil chunking menjaga transaksi pendek.
        $this->assertLessThan(60, $elapsed, "Import 2000 baris terlalu lama: {$elapsed} detik");
    }
}
