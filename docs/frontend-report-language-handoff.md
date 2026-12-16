# Frontend Handoff: Kejelasan Modal Laporan & Pesan API Bahasa Indonesia

Dokumen ini melengkapi [`docs/frontend-reports-handoff.md`](frontend-reports-handoff.md) dengan pemetaan label Indonesia untuk metrik modal/laba administrator, rincian modal per baris pada detail penjualan laporan, serta daftar pesan error/validasi bahasa Indonesia.

---

## 1. Field Laporan Aktual & Label Indonesia yang Disarankan

Seluruh field di bawah sudah tersedia pada `GET /api/v1/admin/reports/summary`, `trends`, `by-sales`, dan `by-product` (khusus `administrator`):

| Field JSON Aktual | Label Indonesia Disarankan | Keterangan |
|---|---|---|
| `gross_sales_before_discount` | Penjualan sebelum diskon | Total nilai kotor penjualan final |
| `sales_discount` | Diskon penjualan | Total diskon baris penjualan final |
| `sales_after_discount` | Penjualan setelah diskon | `gross_sales_before_discount - sales_discount` |
| `posted_return_value` | Nilai retur | Total nilai bersih retur yang diposting pada periode |
| `net_sales` | Penjualan bersih | `sales_after_discount - posted_return_value` |
| `sales_cogs` | Modal barang terjual (sebelum retur) | Jumlah `line_cost_total` snapshot saat finalisasi |
| `return_cogs_reversal` | Pengurang modal karena retur | Jumlah `cost_reversal_amount` snapshot retur periode |
| `net_cogs` | Modal bersih barang terjual | `sales_cogs - return_cogs_reversal` |
| `gross_profit` | Laba kotor | `net_sales - net_cogs` |
| `gross_margin_percent` | Margin laba kotor (%) | `null` jika `net_sales <= 0` |
| `sale_count` | Jumlah transaksi penjualan | Integer pada `data.profit_summary.sale_count` dan `data.items[].sale_count` |
| `return_document_count` | Jumlah dokumen retur | Integer pada `data.profit_summary.return_document_count` dan `data.items[].return_document_count` |
| `pcs_sold` | Jumlah barang terjual (pcs) | Integer pada `data.profit_summary.pcs_sold` dan `data.items[].pcs_sold` |
| `pcs_returned` | Jumlah barang diretur (pcs) | Integer pada `data.profit_summary.pcs_returned` dan `data.items[].pcs_returned` |

### Formula Utama
- **Penjualan bersih** = `sales_after_discount - posted_return_value`
- **Modal bersih barang terjual** = `sales_cogs - return_cogs_reversal`
- **Laba kotor** = `net_sales - net_cogs`

---

## 2. Detail Modal Transaksi Administrator (`GET /api/v1/admin/reports/sales`)

Mulai revisi ini, setiap item penjualan pada `GET /api/v1/admin/reports/sales` menyertakan array `items[]` dengan rincian modal snapshot per baris (tanpa field duplikat, memakai struktur `SaleItem::toApiArray(includeCost: true)`):

| Field Item | Label Indonesia Disarankan | Keterangan |
|---|---|---|
| `total_pieces` | Jumlah (pcs) | Qty terjual dalam pcs |
| `unit_price_snapshot` | Harga satuan (snapshot) | Harga jual per satuan transaksi saat finalisasi |
| `gross_line_amount` | Nilai kotor baris | Nilai sebelum diskon |
| `discount_amount` | Diskon baris | Diskon nominal baris |
| `net_line_amount` | Nilai bersih baris | Nilai transaksi asli setelah diskon |
| `unit_cost_snapshot` | Modal per pcs saat finalisasi | Snapshot `latest_cost_piece` ketika penjualan difinalisasi |
| `line_cost_total` | Total modal baris | `unit_cost_snapshot × total_pieces` |
| `line_gross_profit` | Laba kotor baris (sebelum retur) | `net_line_amount - line_cost_total` |

### Transaksi Asli vs Penyesuaian Retur
- Nilai pada `GET /api/v1/admin/reports/sales` (`net_total`, `cost_total`, `gross_profit`, dan `items[].*`) adalah **nilai transaksi penjualan asli saat finalisasi** (sebelum penyesuaian retur).
- Penyesuaian retur dicatat terpisah pada `GET /api/v1/admin/reports/returns` berdasarkan `posted_at` retur (`refund_due`, `cost_reversal_total`), dan digabungkan pada `summary`, `trends`, `by-sales`, serta `by-product` menjadi `net_sales`, `net_cogs`, dan `gross_profit`.
- Untuk `by-product`, modal dihitung dari **jumlah total modal transaksi** (`SUM(line_cost_total)` dikurangi `SUM(cost_reversal_amount)`), bukan memakai satu modal terbaru maupun rata-rata modal, dan dikelompokkan berdasarkan `product_id` stabil.

---

## 3. Contoh Error Code & Pesan Pengguna (Bahasa Indonesia)

Machine `error.code` dan HTTP status tetap sama seperti kontrak sebelumnya:

| HTTP | `error.code` | `error.message` |
|---|---|---|
| `422` | `VALIDATION_ERROR` | `Data yang dikirim belum valid. Periksa kembali isian Anda.` *(detail field memakai `lang/id/validation.php`)* |
| `401` | `UNAUTHENTICATED` | `Sesi Anda telah berakhir. Silakan masuk kembali.` |
| `401` | `SESSION_REPLACED` | `Akun ini digunakan untuk masuk di perangkat lain.` |
| `401` | `ACCOUNT_DISABLED` | `Akun Anda sedang dinonaktifkan. Hubungi administrator.` |
| `403` | `FORBIDDEN` | `Anda tidak memiliki izin untuk melakukan tindakan ini.` |
| `404` | `NOT_FOUND` | `Data yang diminta tidak ditemukan.` |
| `419` | `CSRF_TOKEN_MISMATCH` | `Sesi halaman telah berakhir. Muat ulang halaman lalu coba lagi.` |
| `429` | `RATE_LIMITED` | `Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.` |

- Data modal, HPP, dan laba tidak pernah dikirim ke `sales` baik pada respons sukses maupun pesan error.

---

## 4. Ringkasan Perubahan Kontrak

1. `GET /api/v1/admin/reports/sales`: setiap elemen pada `data.items` kini menyertakan `items[]` (detail baris penjualan beserta `unit_cost_snapshot`, `line_cost_total`, dan `line_gross_profit` untuk administrator).
2. `APP_LOCALE` default diubah ke `id` dengan kamus [`lang/id/validation.php`](../lang/id/validation.php) sehingga pesan validasi Laravel otomatis berbahasa Indonesia. Jika `.env` lokal Anda masih memakai `APP_LOCALE=en`, ubah menjadi `APP_LOCALE=id`.
3. Tidak ada perubahan nama tabel, kolom, endpoint, enum, maupun machine `error.code`, dan tidak ada migration baru.
