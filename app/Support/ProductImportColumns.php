<?php

namespace App\Support;

/**
 * Definisi kolom template import barang dari Excel/CSV.
 *
 * Satu sumber kebenaran untuk generator template dan parser import, agar
 * header yang diunduh admin selalu sama dengan yang dikenali backend.
 * Kolom dengan tanda * pada header wajib diisi; tanpa * berarti opsional.
 */
class ProductImportColumns
{
    public const EXAMPLE_ITEM_CODE = 'CONTOH-001';

    public const EXAMPLE_NAME = 'Contoh: Boneka Beruang 30 cm (hapus baris ini)';

    /**
     * @return list<array{key: string, header: string, mandatory: bool, width: float, aliases: list<string>, example: string|int|float}>
     */
    public static function definitions(): array
    {
        return [
            [
                'key' => 'item_code',
                'header' => 'Kode Barang*',
                'mandatory' => true,
                'width' => 18.0,
                'aliases' => ['kode barang', 'kode item', 'item_code', 'kode'],
                'example' => self::EXAMPLE_ITEM_CODE,
            ],
            [
                'key' => 'name',
                'header' => 'Nama Barang*',
                'mandatory' => true,
                'width' => 42.0,
                'aliases' => ['nama barang', 'nama item', 'name', 'nama'],
                'example' => self::EXAMPLE_NAME,
            ],
            [
                'key' => 'pieces_per_box',
                'header' => 'Isi per Box*',
                'mandatory' => true,
                'width' => 14.0,
                'aliases' => ['isi per box', 'isi per dus', 'isi box', 'isi dus', 'pieces_per_box'],
                'example' => 12,
            ],
            [
                'key' => 'selling_price_piece',
                'header' => 'Harga Jual per Pcs*',
                'mandatory' => true,
                'width' => 20.0,
                'aliases' => ['harga jual per pcs', 'harga jual pcs', 'harga pcs', 'selling_price_piece'],
                'example' => 25000,
            ],
            [
                'key' => 'selling_price_box',
                'header' => 'Harga Jual per Box',
                'mandatory' => false,
                'width' => 20.0,
                'aliases' => ['harga jual per box', 'harga jual per dus', 'harga jual box', 'harga box', 'harga dus', 'selling_price_box'],
                'example' => 270000,
            ],
            [
                'key' => 'latest_cost_piece',
                'header' => 'Harga Modal per Pcs',
                'mandatory' => false,
                'width' => 20.0,
                'aliases' => ['harga modal per pcs', 'harga modal pcs', 'modal per pcs', 'modal pcs', 'harga modal', 'latest_cost_piece'],
                'example' => 15000,
            ],
            [
                'key' => 'initial_stock_box',
                'header' => 'Stok Awal Box',
                'mandatory' => false,
                'width' => 15.0,
                'aliases' => ['stok awal box', 'stok awal dus', 'initial_stock_box'],
                'example' => 2,
            ],
            [
                'key' => 'initial_stock_pcs',
                'header' => 'Stok Awal Pcs',
                'mandatory' => false,
                'width' => 15.0,
                'aliases' => ['stok awal pcs', 'initial_stock_pcs'],
                'example' => 0,
            ],
            [
                'key' => 'is_active',
                'header' => 'Status Aktif',
                'mandatory' => false,
                'width' => 14.0,
                'aliases' => ['status aktif', 'status', 'aktif', 'is_active'],
                'example' => 'Aktif',
            ],
        ];
    }

    /**
     * Petakan sel header mentah ke key kolom. Mengembalikan null bila
     * header tidak dikenali (kolom asing diabaikan saat import).
     */
    public static function keyForHeader(mixed $header): ?string
    {
        if (! is_string($header) && ! is_numeric($header)) {
            return null;
        }

        $normalized = self::normalizeHeader((string) $header);
        if ($normalized === '') {
            return null;
        }

        foreach (self::definitions() as $definition) {
            if (in_array($normalized, $definition['aliases'], true)) {
                return $definition['key'];
            }
        }

        return null;
    }

    public static function normalizeHeader(string $header): string
    {
        // Buang BOM (CSV dari Excel), tanda *, dan rapikan spasi.
        $header = str_replace("\xEF\xBB\xBF", '', $header);
        $header = str_replace('*', '', $header);
        $header = mb_strtolower(trim($header), 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $header));
    }

    /**
     * @return list<string> header kolom wajib, untuk pesan error file.
     */
    public static function mandatoryHeaders(): array
    {
        return array_values(array_map(
            static fn (array $definition): string => $definition['header'],
            array_filter(
                self::definitions(),
                static fn (array $definition): bool => $definition['mandatory'],
            ),
        ));
    }

    public static function labelFor(string $key): string
    {
        foreach (self::definitions() as $definition) {
            if ($definition['key'] === $key) {
                return rtrim($definition['header'], '*');
            }
        }

        return $key;
    }
}
