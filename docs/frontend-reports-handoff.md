# Frontend Handoff: Laporan Penjualan, Pembayaran/Refund, & Laba Kotor (Tahap 7A)

Dokumen ini menjelaskan kontrak API aktual untuk modul laporan harian/bulanan pada Kelvin Toys Laravel API.

---

## 1. Otorisasi, Scope, & Batasan

- **Hanya Administrator:** Seluruh endpoint di bawah `/api/v1/admin/reports/*` hanya dapat diakses oleh role `administrator` (`403 FORBIDDEN` untuk `sales`, `401 UNAUTHENTICATED` jika token/sesi dicabut atau akun nonaktif). Tidak ada public report URL.
- **Laba Kotor (Bukan Laba Bersih):** Laporan ini hanya menghitung penjualan final, retur posted, HPP snapshot, dan pergerakan pembayaran/refund. **Tidak termasuk** biaya operasional, gaji, saldo awal kas/bank, maupun nilai kerugian barang rusak.
- **Read-Only & Snapshot Konsisten:** Seluruh endpoint bersifat read-only. Pada MySQL, beberapa query agregasi per tabel dijalankan dalam satu transaksi `REPEATABLE READ` agar ringkasan periode konsisten terhadap satu snapshot MVCC.

---

## 2. Kebijakan Tanggal & Timezone

- **Timezone Bisnis Configurable:** `config/reports.php` (`REPORT_BUSINESS_TIMEZONE`, default `"Asia/Jakarta"`).
- **Batas Tanggal UI:** `date_from` dan `date_to` (`YYYY-MM-DD`) diperlakukan sebagai tanggal lokal bisnis dan dikonversi menjadi rentang timestamp UTC `[start_inclusive, end_exclusive)`.
  - Default jika tidak dikirim: tanggal 1 bulan berjalan s/d hari ini pada `business_timezone`.
  - Batas rentang maksimum configurable: `REPORT_MAX_RANGE_DAYS` (default `366` hari; tidak dibatasi 3 bulan secara hardcoded). Jika melebihi batas: `422 REPORT_RANGE_EXCEEDED`. Jika `date_to < date_from`: `422 INVALID_DATE_RANGE`.
- **Sumber Tanggal Masing-Masing Metrik:**
  1. **Penjualan & Pembayaran Masuk:** berdasarkan `sales.finalized_at` (bukan `orders.created_at` draft).
  2. **Retur & Pembalikan HPP:** berdasarkan `sales_returns.posted_at`. Retur di bulan berikutnya tidak mengubah laporan bulan penjualan asal.
  3. **Refund Keluar:** berdasarkan `sales_return_refunds.settled_at`.
  4. **Inspeksi Barang Kembali:** pemindahan `return_pending_inspection` -> `sellable`/`unsellable` tidak membalik HPP dua kali dan tidak mengurangi laba lagi.
  5. **Refund Tertunda:** ditampilkan terpisah sebagai `"Refund tertunda saat ini"` beserta timestamp `as_of` (bukan total historis per tanggal).

---

## 3. Definisi Metrik & Formula

Semua nominal uang berupa **decimal string** (2 angka desimal), tanpa clamping ke nol (nilai negatif sah bila periode hanya berisi retur):

- `sales_after_discount = gross_sales_before_discount - sales_discount`
- `net_sales = sales_after_discount - posted_return_value`
- `net_cogs = sales_cogs - return_cogs_reversal`
- `gross_profit = net_sales - net_cogs`
- `gross_margin_percent`: `round(gross_profit / net_sales * 100, 2)` sebagai decimal string jika `net_sales > 0`; **`null`** jika `net_sales <= 0` (mencegah pembagian nol).
- Jumlah transaksi & qty (integer non-negatif pada `data.profit_summary.*` dan `data.items[].*`): `sale_count` (jumlah transaksi penjualan final), `return_document_count` (jumlah dokumen retur posted), `pcs_sold`, dan `pcs_returned`. Lihat juga [`docs/frontend-report-counts-handoff.md`](frontend-report-counts-handoff.md).
- `net_cash_movement = cash_received_applied - cash_refunded` (memakai `cash_applied`, bukan `cash_tendered` sebelum kembalian).
- `net_transfer_movement = transfer_received - transfer_refunded`.

**Contoh Perhitungan (Fixture Terverifikasi):**
- Penjualan 10 pcs: gross `"100000.00"`, diskon `"10000.00"` -> `sales_after_discount = "90000.00"`, HPP snapshot `7000/pcs` (`sales_cogs = "70000.00"`).
- Retur 3 pcs dalam periode sama: `posted_return_value = "27000.00"`, `return_cogs_reversal = "21000.00"`.
- Hasil gabungan: `net_sales = "63000.00"`, `net_cogs = "49000.00"`, `gross_profit = "14000.00"`, `gross_margin_percent = "22.22"`.

---

## 4. Daftar Endpoint

Semua endpoint mendukung query param dasar: `date_from`, `date_to`, dan `sales_id` (opsional, mengatribusikan penjualan/retur/refund ke `sales_owner_id` pemilik penjualan asal, bukan admin pemroses).

### A. Ringkasan Periode
```http
GET /api/v1/admin/reports/summary?date_from=2026-11-01&date_to=2026-11-30&sales_id=
```
Respons `200 OK` berisi `data.metadata`, `data.profit_summary`, `data.payment_and_refund_movements`, dan `data.current_pending_refunds` (`label`, `as_of`, `pending_return_count`, `pending_refund_amount`).

### B. Tren Harian / Bulanan
```http
GET /api/v1/admin/reports/trends?date_from=2026-11-01&date_to=2026-11-30&grouping=day&sales_id=
```
- `grouping`: `"day"` (default) atau `"month"`.

### C. Rekap Per Sales
```http
GET /api/v1/admin/reports/by-sales?date_from=2026-11-01&date_to=2026-11-30&sales_id=
```
- Dikelompokkan berdasarkan `sales_owner_id`; label menggunakan `users.name` saat ini dengan fallback ke `sales_owner_name_snapshot`.

### D. Rekap Per Produk (Paginated)
```http
GET /api/v1/admin/reports/by-product?date_from=2026-11-01&date_to=2026-11-30&per_page=25&page=1&sort_by=net_sales&sort_dir=desc
```
- Dikelompokkan ketat berdasarkan `product_id` stabil (produk baru dengan `item_code` yang sama tidak pernah digabung dengan histori ID lama).
- `sort_by`: `net_sales` (default), `gross_profit`, `pcs_sold`, `net_pcs`, `product_id`.
- `sort_dir`: `desc` (default) atau `asc`.

### E. Detail Penjualan Final (Paginated)
```http
GET /api/v1/admin/reports/sales?date_from=2026-11-01&date_to=2026-11-30&per_page=25&sort_by=finalized_at&sort_dir=desc
```
- Menggunakan serializer `Sale::toApiArray(includeCost: true)` pada rentang `finalized_at` di `business_timezone` (`sort_by`: `finalized_at`, `net_total`, `gross_profit`).

### F. Detail Retur Posted (Paginated)
```http
GET /api/v1/admin/reports/returns?date_from=2026-11-01&date_to=2026-11-30&per_page=25&sort_by=posted_at&sort_dir=desc
```
- Menggunakan serializer `SalesReturn::toApiArray(includeCost: true)` pada rentang `posted_at` di `business_timezone` (`sort_by`: `posted_at`, `refund_due`).
