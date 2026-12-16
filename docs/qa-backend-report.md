# Laporan Audit QA Backend Kelvin Toys (Tahap 8A)

> [!IMPORTANT]
> **Status Kesiapan:** Backend **belum dinyatakan siap produksi** karena uji concurrency multi-koneksi paralel nyata, runtime proses server/Reverb/queue/scheduler, konfigurasi VPS HTTPS/WSS, serta backup/restore test belum dijalankan.

---

## 1. Inventarisasi Implementasi

| Modul | Status | Catatan Verifikasi |
|---|---|---|
| Auth admin/sales & session replacement | Implemented and tested | Web cookie/CSRF + Android Bearer Sanctum, single active session sales via `auth_version` |
| Master produk, customer, & hard delete terbatas | Implemented and tested | Optimistic concurrency (`version`), hard delete diblokir jika ada saldo/riwayat |
| Stok awal, restock, modal terbaru | Implemented and tested | `/api/v1/admin/products/unified` dan `/api/v1/admin/inventory/restock`, idempotent |
| Stok tidak layak jual & penyesuaian fisik | Implemented and tested | 5 operasi kondisi + ledger berpasangan (`pair_group_id`) |
| Temporary hold, heartbeat, expiry, realtime | Implemented and tested | Hold TTL 180s, scheduler `app:release-expired-holds`, private broadcast channels |
| Confirmed booking | Implemented and tested | Transaksi atomik, `lockForUpdate()`, `available = sellable - reserved - active_holds` |
| Finalisasi penjualan & pembayaran | Implemented and tested | Diskon nominal per baris, pembayaran lunas (`cash` / `transfer` / `mixed`), snapshot modal |
| Data invoice & audit cetak | Implemented and tested | Admin-only, tanpa nomor SI, tanpa modal/HPP/profit, `sales_owner_name_snapshot` |
| Retur, refund manual, pemeriksaan barang | Implemented and tested | Bucket `return_pending_inspection`, rounding kumulatif integer-cent, unique refund DB constraint |
| Laporan harian/bulanan & count | Implemented and tested | Agregasi terpisah (`REPEATABLE READ`), `sale_count`, `return_document_count`, `pcs_sold`, `pcs_returned` |
| Audit invarian read-only | Implemented and tested | `php artisan app:audit-inventory-invariants` (tanpa auto-repair) |
| Export PDF/Excel backend, retensi 3 bulan, penukaran barang | Missing (di luar scope) | Sengaja belum diimplementasikan sesuai keputusan proyek |

---

## 2. Lapisan Pengujian: Apa yang Sudah Dibuktikan vs. Belum Diuji

| Lapisan Pengujian | Status | Bukti Aktual |
|---|---|---|
| **Laravel HTTP Feature / Integration Test** (1 proses PHP, `RefreshDatabase`) | **Dijalankan & Lulus** | MySQL (`vendor/bin/phpunit -c phpunit.mysql.xml`, exit code `0`): **90/90 lulus, 0 gagal, 0 skipped (1325 assertions)**; SQLite (`php artisan test`, exit code `0`): **86 lulus, 4 skipped (1302 assertions)**. Termasuk E2E Skenario A–I di [`EndToEndBusinessFlowTest.php`](../tests/Feature/Api/V1/EndToEndBusinessFlowTest.php) dan `app:audit-inventory-invariants` exit code `0`. |
| **Pengujian Endpoint via Proses Server Nyata** (Nginx/PHP-FPM paralel) | **Belum diuji** | Belum ada uji race condition multi-koneksi paralel nyata (2+ koneksi DB terpisah menembak stok/retur/refund bersamaan). |
| **Reverb / Queue / Scheduler Runtime** | **Belum diuji** | Hanya diuji lewat `Event::fake` dan pemanggilan Artisan/service; daemon Reverb, `queue:work`, dan cron `schedule:run` belum diuji end-to-end di runtime. |
| **Browser / Android End-to-End** | **Belum diuji di repo ini** | Pengujian klien Flutter Web & Android dilakukan terpisah di sisi frontend/staging. |

---

## 3. Rincian 4 Test yang Dilewati pada SQLite

Berikut rincian aktual keempat test yang memiliki `markTestSkipped()` (berdasarkan pemeriksaan source):

1. **`AuthAndSessionTest::test_web_login_without_csrf_token_is_rejected_with_419_when_csrf_is_active`**
   - *Jenis:* Test middleware CSRF, **bukan** test concurrency.
   - *Status aktual:* Pada **SQLite (`phpunit.xml`, `APP_ENV=testing`)**, test ini **dilewati** karena `runningUnitTests()` bernilai `true` dan framework menonaktifkan `ValidateCsrfToken`. Pada **MySQL (`phpunit.mysql.xml`, `APP_ENV=testing.mysql`)**, `runningUnitTests()` bernilai `false` sehingga middleware `ValidateCsrfToken` aktif dan test ini **benar-benar dieksekusi serta lulus** (`419 CSRF_TOKEN_MISMATCH`).
2. **`StockOperationTest::test_sequential_restock_transfer_and_adjustment_consistency_on_mysql`**
   - *Skenario:* 1 koneksi/proses menjalankan `restock (+20)` → `mark-unsellable (6)` → `adjust (14 -> 15)` secara berurutan pada MySQL.
   - *Jenis:* **Simulasi sequential** (1 koneksi di dalam transaksi `RefreshDatabase`), **bukan** parallel contention nyata.
   - *Assertion:* `sellable_stock === 15`, `unsellable_stock === 6`.
3. **`SalesReturnTest::test_concurrent_returns_respect_sold_qty_on_mysql`**
   - *Skenario:* 1 koneksi/proses memanggil `ReturnService::postReturn()` dua kali berurutan memakai `preview_fingerprint` yang sama dari sebelum retur pertama (untuk 2 pcs terjual).
   - *Jenis:* **Simulasi sequential** (1 koneksi), **bukan** parallel contention nyata.
   - *Assertion:* Panggilan kedua ditolak `RETURN_QTY_EXCEEDED` dan `SalesReturn::count() === 1`.
4. **`InventoryAndCostTest::test_concurrent_restock_processes_do_not_lose_updates_on_mysql`**
   - *Skenario:* 1 koneksi/proses menjalankan loop `for ($i = 1; $i <= 5)` melakukan `POST /api/v1/admin/inventory/restock` masing-masing `10` pcs.
   - *Jenis:* **Simulasi sequential** (1 koneksi di dalam `RefreshDatabase`), **bukan** multi-proses paralel nyata (pesan skip sebelumnya telah diperbaiki agar tidak menyesatkan).
   - *Assertion:* `sellable_stock === 50` dan `StockMovement::count() === 5`.

---

## 4. Pencabutan Akses WebSocket (Berdasarkan Pemeriksaan Middleware & Channel)

> [!NOTE]
> Bagian ini merupakan hasil pemeriksaan source [`bootstrap/app.php`](../bootstrap/app.php), [`routes/channels.php`](../routes/channels.php), dan [`EnsureValidAuthSession.php`](../app/Http/Middleware/EnsureValidAuthSession.php), **bukan** hasil uji runtime server Reverb.

- **Saat Subscribe / Reconnect (`POST /broadcasting/auth`):**
  - Melewati middleware `EnsureFrontendRequestsAreStateful`, `auth:sanctum`, dan `auth.session_valid` (`EnsureValidAuthSession`), lalu callback `Broadcast::channel(...)` memeriksa `$user->is_active` dan role (`administrator` atau `sales`).
  - Jika sesi sales digantikan login baru (`SESSION_REPLACED`), akun dinonaktifkan (`ACCOUNT_DISABLED`), atau token dicabut / password direset (`auth_version` naik), permintaan subscribe/reconnect **ditolak `401`**.
- **Pada Koneksi WebSocket yang Sudah Terbentuk (Keterbatasan Akses Realtime Terbuka):**
  - Server **tidak** memutus koneksi socket yang sudah terhubung dan **tidak** melakukan revalidasi berkala pada frame socket aktif.
  - Koneksi sesi lama yang sudah terbentuk **masih dapat menerima event broadcast hingga disconnect/reconnect** — ini merupakan **keterbatasan akses realtime yang masih terbuka** (bukan tanpa risiko), meskipun payload event dibatasi hanya pada `product_id`, `inventory_revision`, `reason`, dan `server_time`, serta request HTTP lanjutan ditolak `401`.

---

## 5. Prioritas Sebelum Produksi

1. **Wajib Sebelum Produksi (Blocker P1/P0):**
   - Uji concurrency multi-koneksi paralel nyata pada MySQL (stok terakhir/hold/confirm, retur, double refund).
   - Verifikasi pembatasan akses, HTTPS/WSS reverse proxy, `APP_DEBUG=false`, `APP_LOCALE=id`, dan proses background nyata (Reverb, queue worker, scheduler `app:release-expired-holds`).
   - Backup database ke luar VPS dan uji restore pada database terpisah.
2. **Target Desain Kapasitas Awal (Belum Dibenchmark):**
   - Target desain awal adalah ~10.000 produk dan `< 5` pengguna bersamaan; kapasitas ini **belum dibenchmark** dengan pengujian beban nyata.
3. **Pengujian Lanjutan (Non-Blocker Go-Live Awal):**
   - Benchmark volume ratusan ribu baris transaksi merupakan pengujian lanjutan untuk pemantauan jangka panjang (mis. optimasi pagination PHP pada `by-product`), bukan syarat untuk langsung menaikkan spesifikasi server di awal.
