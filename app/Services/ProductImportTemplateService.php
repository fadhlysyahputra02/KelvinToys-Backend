<?php

namespace App\Services;

use App\Support\ProductImportColumns;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Validation\Rules\ListValidationRule;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Membuat file template import barang (.xlsx) yang diunduh admin dari
 * aplikasi. Header berwarna oranye tema Kelvin Toys, kolom wajib ditandai
 * *, ada baris legenda, satu baris contoh, dan sheet Petunjuk.
 */
class ProductImportTemplateService
{
    public const FILE_NAME = 'template-import-barang-kelvintoys.xlsx';

    private const ORANGE = 'EA580C';

    private const ORANGE_SOFT = 'FFF4EC';

    private const ORANGE_BORDER = 'FED7AA';

    private const INK = '1C1917';

    private const MUTED = '645D57';

    /**
     * Tulis template ke path tujuan.
     */
    public function writeTo(string $path): void
    {
        $definitions = ProductImportColumns::definitions();
        $columnCount = count($definitions);

        $options = new Options(
            pageSetup: new PageSetup(
                PageOrientation::LANDSCAPE,
                PaperSize::A4,
                fitToHeight: 0,
                fitToWidth: 1,
            ),
        );
        foreach ($definitions as $index => $definition) {
            // OpenSpout memakai indeks kolom mulai 1 untuk lebar kolom.
            $options->setColumnWidth($definition['width'], $index + 1);
        }
        // Baris legenda digabung selebar tabel.
        $options->mergeCells(0, 1, $columnCount - 1, 1);
        // Setiap baris sheet Petunjuk (sheet indeks 1) digabung selebar
        // tabel agar teks panjang tidak terpotong lebar kolom pertama.
        foreach ($this->instructionRows() as $index => $row) {
            $options->mergeCells(0, $index + 1, $columnCount - 1, $index + 1, 1);
        }
        // Dropdown Status Aktif pada kolom terakhir (kolom indeks 0-based).
        $options->addValidation(
            $columnCount - 1,
            3,
            $columnCount - 1,
            5003,
            new ListValidationRule(['Aktif', 'Nonaktif']),
        );

        $writer = new Writer($options);
        $writer->openToFile($path);

        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName('Import Barang');
            // Bekukan baris legenda + header agar tetap terlihat saat scroll.
            $sheet->setSheetView(new SheetView(freezeRow: 3));

            $writer->addRow($this->legendRow($columnCount));
            $writer->addRow($this->headerRow($definitions));
            $writer->addRow($this->exampleRow($definitions));
            // Beberapa baris kosong berformat agar harga langsung tampil
            // dengan pemisah ribuan saat admin mengetik.
            for ($i = 0; $i < 20; $i++) {
                $writer->addRow($this->blankFormattedRow($definitions));
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Petunjuk');
            foreach ($this->instructionRows() as $row) {
                $writer->addRow($row);
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     */
    private function legendRow(int $columnCount): Row
    {
        $style = new Style(
            fontSize: 11,
            fontColor: '9A3412',
            backgroundColor: self::ORANGE_SOFT,
            cellVerticalAlignment: CellVerticalAlignment::CENTER,
            shouldWrapText: true,
        );

        $cells = [
            new StringCell(
                'Template Import Barang Kelvin Toys — tanda * = wajib diisi, tanpa * = opsional. '
                .'Hapus atau ganti baris contoh, lalu isi data mulai baris di bawah header.',
                $style,
            ),
        ];
        for ($i = 1; $i < $columnCount; $i++) {
            $cells[] = new StringCell('', $style);
        }

        return new Row($cells, 30.0);
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     */
    private function headerRow(array $definitions): Row
    {
        $border = new Border(
            new BorderPart(BorderName::BOTTOM, 'C2410C', BorderWidth::MEDIUM, BorderStyle::SOLID),
        );
        $style = new Style(
            fontBold: true,
            fontSize: 11,
            fontColor: 'FFFFFF',
            backgroundColor: self::ORANGE,
            cellAlignment: CellAlignment::CENTER,
            cellVerticalAlignment: CellVerticalAlignment::CENTER,
            shouldWrapText: true,
            border: $border,
        );

        $cells = array_map(
            static fn (array $definition): StringCell => new StringCell($definition['header'], $style),
            $definitions,
        );

        return new Row($cells, 32.0);
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     */
    private function exampleRow(array $definitions): Row
    {
        $cells = [];
        foreach ($definitions as $definition) {
            $cells[] = $this->cellFor($definition, $definition['example'], example: true);
        }

        return new Row($cells, 20.0);
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     */
    private function blankFormattedRow(array $definitions): Row
    {
        $cells = [];
        foreach ($definitions as $definition) {
            $cells[] = $this->cellFor($definition, null, example: false);
        }

        return new Row($cells);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function cellFor(array $definition, string|int|float|null $value, bool $example): StringCell|NumericCell
    {
        $moneyKeys = ['selling_price_piece', 'selling_price_box', 'latest_cost_piece'];
        $integerKeys = ['pieces_per_box', 'initial_stock_box', 'initial_stock_pcs'];

        $format = null;
        if (in_array($definition['key'], $moneyKeys, true)) {
            $format = '#,##0';
        } elseif (in_array($definition['key'], $integerKeys, true)) {
            $format = '#,##0';
        }

        $style = new Style(
            fontItalic: $example,
            fontSize: 11,
            fontColor: $example ? self::MUTED : self::INK,
            backgroundColor: $example ? self::ORANGE_SOFT : null,
            format: $format,
        );

        if ($value === null) {
            return new StringCell('', $style);
        }

        if (is_int($value) || is_float($value)) {
            return new NumericCell($value, $style);
        }

        return new StringCell($value, $style);
    }

    /**
     * @return list<Row>
     */
    private function instructionRows(): array
    {
        $titleStyle = new Style(fontBold: true, fontSize: 14, fontColor: 'C2410C');
        $headingStyle = new Style(fontBold: true, fontSize: 11, fontColor: self::INK);
        $bodyStyle = new Style(fontSize: 11, fontColor: self::INK, shouldWrapText: true);

        $lines = [
            ['Petunjuk Import Barang Kelvin Toys', $titleStyle, 24.0],
            ['', $bodyStyle, 8.0],
            ['Cara mengisi', $headingStyle, 18.0],
            ['1. Isi data pada sheet "Import Barang", mulai baris di bawah header oranye.', $bodyStyle, 18.0],
            ['2. Kolom bertanda * wajib diisi. Kolom tanpa * boleh dikosongkan.', $bodyStyle, 18.0],
            ['3. Hapus atau ganti baris contoh (CONTOH-001). Baris contoh yang tidak diubah akan dilewati otomatis.', $bodyStyle, 30.0],
            ['4. Satu baris = satu barang. Kode Barang harus unik di toko Anda.', $bodyStyle, 18.0],
            ['', $bodyStyle, 8.0],
            ['Kolom', $headingStyle, 18.0],
            ['Kode Barang* — kode unik barang, misalnya BNK-001. Huruf kecil akan diubah menjadi huruf besar.', $bodyStyle, 30.0],
            ['Nama Barang* — nama barang yang tampil di aplikasi.', $bodyStyle, 18.0],
            ['Isi per Box* — jumlah pcs dalam satu box/dus, minimal 1.', $bodyStyle, 18.0],
            ['Harga Jual per Pcs* — harga jual satu pcs. Boleh ditulis 25000 atau 25.000.', $bodyStyle, 30.0],
            ['Harga Jual per Box — bila kosong, dihitung otomatis dari Harga Jual per Pcs × Isi per Box (barang baru).', $bodyStyle, 30.0],
            ['Harga Modal per Pcs — modal acuan per pcs. Wajib diisi bila Stok Awal diisi.', $bodyStyle, 30.0],
            ['Stok Awal Box & Stok Awal Pcs — stok awal barang; boleh diisi salah satu atau keduanya, totalnya dijumlahkan. Hanya untuk barang yang belum punya riwayat stok.', $bodyStyle, 42.0],
            ['Status Aktif — isi Aktif atau Nonaktif. Bila kosong dianggap Aktif (barang baru).', $bodyStyle, 30.0],
            ['', $bodyStyle, 8.0],
            ['Aturan import', $headingStyle, 18.0],
            ['- Maksimal 5.000 baris data dan ukuran file 5 MB per import.', $bodyStyle, 18.0],
            ['- Mode "Tambah saja": barang dengan kode yang sudah ada dilewati.', $bodyStyle, 18.0],
            ['- Mode "Perbarui yang sudah ada": nama, isi box, harga, modal, dan status barang lama diperbarui dari file. Kolom opsional yang kosong tidak mengubah data lama.', $bodyStyle, 42.0],
            ['- Stok awal dicatat sebagai penerimaan stok awal resmi beserta modal dan riwayat pergerakannya. Barang yang sudah punya riwayat stok tidak bisa diberi stok awal lagi; barisnya akan dilaporkan gagal.', $bodyStyle, 42.0],
            ['- Baris yang tidak valid tidak menggagalkan seluruh file. Setelah import, aplikasi menampilkan laporan per baris beserta alasannya.', $bodyStyle, 42.0],
            ['- Simpan file sebagai .xlsx (atau .csv). File .xls lama tidak didukung.', $bodyStyle, 18.0],
        ];

        return array_map(
            static fn (array $line): Row => new Row(
                [new StringCell($line[0], $line[1])],
                $line[2],
            ),
            $lines,
        );
    }
}
