<?php

namespace App\Support;

/**
 * Parser angka dari sel Excel/CSV dengan kebiasaan penulisan Indonesia.
 *
 * Menerima angka asli Excel (int/float) maupun teks:
 *  - "5000000"     -> 5000000
 *  - "5.000.000"   -> 5000000   (titik = pemisah ribuan)
 *  - "5.000.000,50"-> 5000000.50 (koma = desimal)
 *  - "15000.50"    -> 15000.50  (titik desimal ala Inggris, 1-2 digit)
 *  - "Rp 25.000"   -> 25000
 *
 * Mengembalikan string desimal ternormalisasi ("5000000.50") atau null
 * bila nilai kosong/tidak dapat dibaca sebagai angka non-negatif.
 */
class IndonesianNumberParser
{
    public static function parse(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value < 0 ? null : (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value) || $value < 0) {
                return null;
            }

            // Hindari notasi ilmiah dan sisa floating point.
            $formatted = number_format($value, 2, '.', '');
            $formatted = rtrim(rtrim($formatted, '0'), '.');

            return $formatted === '' ? '0' : $formatted;
        }

        if (! is_string($value)) {
            return null;
        }

        $raw = trim($value);
        if ($raw === '' || $raw === '-') {
            return null;
        }

        // Buang awalan mata uang dan spasi pemisah ribuan.
        $raw = (string) preg_replace('/^rp\.?\s*/i', '', $raw);
        $raw = str_replace([' ', "\u{00A0}"], '', $raw);

        if (str_contains($raw, ',')) {
            // Koma = desimal, titik = ribuan: 5.000.000,50
            if (! preg_match('/^\d{1,3}(\.\d{3})*(,\d{1,2})?$/', $raw)
                && ! preg_match('/^\d+(,\d{1,2})?$/', $raw)) {
                return null;
            }
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
            // Titik ribuan tanpa desimal: 5.000.000 / 15.000
            $raw = str_replace('.', '', $raw);
        } elseif (! preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
            return null;
        }

        // Normalisasi nol di depan dan pecahan.
        if (str_contains($raw, '.')) {
            [$whole, $fraction] = explode('.', $raw, 2);
            $whole = ltrim($whole, '0');
            $fraction = rtrim($fraction, '0');
            $whole = $whole === '' ? '0' : $whole;

            return $fraction === '' ? $whole : "{$whole}.{$fraction}";
        }

        $raw = ltrim($raw, '0');

        return $raw === '' ? '0' : $raw;
    }

    /**
     * Parse bilangan bulat (isi box, stok). Null bila kosong, bukan angka,
     * atau mengandung pecahan.
     */
    public static function parseInteger(mixed $value): ?int
    {
        $parsed = self::parse($value);
        if ($parsed === null || str_contains($parsed, '.')) {
            return null;
        }

        // Jaga dari overflow int pada input ekstrem.
        if (strlen($parsed) > 15) {
            return null;
        }

        return (int) $parsed;
    }

    public static function isEmpty(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }
}
