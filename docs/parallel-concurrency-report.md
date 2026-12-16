# Laporan Pengujian Concurrency Paralel Nyata (Tahap 8B)

---

## 1. Verifikasi Database Testing & Metode Multi-Proses

- **Database & User Terisolasi (`APP_ENV=testing.mysql`):**
  - Verifikasi langsung: `DATABASE() = kelvin_toys_test`, `CURRENT_USER() = kelvin_toys_test_user@127.0.0.1`, `1 = ok`.
- **Harness:** [`ParallelConcurrencyTest.php`](../tests/Feature/Api/V1/ParallelConcurrencyTest.php) menggunakan `proc_open()` untuk meluncurkan **2 proses PHP CLI independen** ([`tests/Support/parallel_worker.php`](../tests/Support/parallel_worker.php)) dengan koneksi MySQL masing-masing ke `kelvin_toys_test`.
- **Barrier Sinkronisasi:** Fixture di-commit terlebih dahulu tanpa `RefreshDatabase` agar terlihat oleh kedua koneksi; kedua worker menulis `ready_1` dan `ready_2`, lalu menunggu file `go` (timeout 10 detik) sebelum menembak transaksi bersamaan.
- **Klarifikasi Lapisan Pengujian:** Worker memanggil layer service aplikasi secara langsung (`DraftHoldService`, `FinalizationService`, `StockReceiptService`, `ReturnService`, `StockOperationService`), bukan melalui proses HTTP server Nginx/PHP-FPM. Karena itu, error yang muncul pada eksekusi awal adalah uncaught `QueryException` di layer service (yang pada endpoint HTTP akan menjadi HTTP `500` jika tidak ditangani), bukan respons HTTP server nyata yang diukur lewat port `8000`.

---

## 2. Bug yang Ditemukan, Perbaikan, & Audit Keamanan Retry

### A. Temuan Deadlock InnoDB (`SQLSTATE[40001]: 1213`)
Pada eksekusi paralel awal sebelum retry ditambahkan, **4 dari 6 skenario (B, C, D, E)** melempar `Illuminate\Database\QueryException` dengan pesan **`SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock`**:
- **Akar Penyebab:** Sebelum menyentuh row bisnis (`orders`, `products`, `sales`, `sales_returns`), service melakukan `SELECT ... FOR UPDATE` pada `idempotency_keys` / `stock_receipts` untuk key yang belum ada (mengambil gap/next-key lock InnoDB), lalu mengambil `FOR UPDATE` pada row bisnis dan melakukan `INSERT` ke unique index yang sama. Saat 2 proses berjalan bersamaan, keduanya memicu InnoDB deadlock (`1213`) sementara `DB::transaction()` default hanya mencoba `1` kali tanpa retry.
- **Perbaikan Terbatas:** Menambahkan bounded deadlock retry **`DB::transaction(..., 3)`** (maksimum 3 percobaan untuk `DeadlockException` / `SQLSTATE 40001`) pada lima service:
  - [`FinalizationService.php`](../app/Services/FinalizationService.php)
  - [`StockReceiptService.php`](../app/Services/StockReceiptService.php)
  - [`ReturnService.php`](../app/Services/ReturnService.php)
  - [`DraftHoldService.php`](../app/Services/DraftHoldService.php)
  - [`StockOperationService.php`](../app/Services/StockOperationService.php)

### B. Audit Keamanan Ulang Callback `DB::transaction(..., 3)`
Hasil audit terhadap seluruh closure transaksi pada kelima service di atas:
1. **Seluruh mutasi dalam transaksi:** Perubahan stok, ledger `stock_movements`, dokumen, payment/refund, `idempotency_keys`, dan `audit_logs` seluruhnya berada di dalam closure transaksi sehingga ikut rollback bersih bila deadlock terjadi.
2. **Tidak ada side effect sebelum commit & tidak ada event ganda:** Tidak ada panggilan langsung `event(...)`, `Storage::`, atau penulisan file di dalam closure. Seluruh broadcast realtime memakai [`InventoryBroadcaster::dispatchAfterCommit()`](../app/Support/InventoryBroadcaster.php) (`DB::afterCommit(...)`); `TransactionManager` Laravel membuang callback `afterCommit` pada percobaan yang rollback dan hanya mengeksekusinya sekali setelah percobaan yang berhasil commit.
3. **Tidak ada capture variabel mutable (`&$`) atau nested transaction:** Seluruh variabel yang ditangkap via `use (...)` adalah scalar/string/array yang dinormalisasi sebelum transaksi serta `User $actor` read-only; tidak ada akumulasi saldo/nominal antar percobaan, dan tidak ada nested `DB::transaction()`.

### C. Perilaku Jika Batas Retry (3×) Habis
- Jika ketiga percobaan masih gagal karena deadlock, `DB::transaction(..., 3)` **tidak** menyembunyikan error sebagai sukses maupun meninggalkan commit parsial; `QueryException`/`DeadlockException` dilempar keluar dan pada layer HTTP akan dikembalikan sebagai kegagalan server (`500`).
- Klien/frontend **tidak boleh** membuat transaksi baru dengan `idempotency_key` baru secara otomatis pada kegagalan tak dikenal/timeout, melainkan memuat ulang status terbaru atau mengirim ulang dengan `idempotency_key` yang **sama** agar replay protection tetap menjamin efek tepat satu kali.

---

## 3. Skenario, Pengulangan, & Hasil Aktual

Setiap skenario dijalankan **3 iterasi paralel** (total **18 balapan 2-proses**) pada `kelvin_toys_test`, diikuti `php artisan app:audit-inventory-invariants` (exit code `0`) pada tiap iterasi:

| Skenario | Iterasi | Hasil & Bukti Assertion |
|---|---|---|
| **A. Rebutan Stok Terakhir** (sellable 20, 2 sales hold 15 pcs bersamaan) | 3x | **Lulus.** Tepat 1 sukses, 1 ditolak `INSUFFICIENT_AVAILABLE_STOCK`. Hold aktif = `15`, `available_stock = 5`, invarian `0`. |
| **B. Finalisasi Order Sama** (2 admin, key berbeda) | 3x | **Lulus.** Tepat 1 `Sale` & 1 `SalePayment` tercipta, `sellable_stock` berkurang sekali (`20 -> 16`), `reserved_stock = 0`. |
| **C. Request Identik Diulang Bersamaan** (restock key & payload sama) | 3x | **Lulus.** Kedua worker selesai sukses (`1` baru + `1` `idempotent_replay: true`), `receipt_id` identik, `StockReceipt = 1`, `sellable = 15`. |
| **D. Retur Bersamaan** (sold 10 pcs, 2 retur @ 7 pcs bersamaan) | 3x | **Lulus.** Tepat 1 retur sukses (`SalesReturn = 1`), `return_pending_inspection_stock = 7`, total retur tidak melebihi 10 pcs. |
| **E. Refund Bersamaan** (1 retur, 2 settlement key berbeda) | 3x | **Lulus.** Tepat 1 `SalesReturnRefund` tercipta, yang kedua ditolak `RETURN_ALREADY_REFUNDED`, `refund_paid = 20000.00`. |
| **F. Hold 15 vs Mark Unsellable 10** (sellable 20) | 3x | **Lulus.** Tepat 1 operasi sukses, `available_stock >= 0`, `sellable_stock >= active_holds + reserved_stock`, invarian `0`. |

---

## 4. Bukti Eksekusi Terakhir Setelah Semua Perubahan

- **Perintah:** `/usr/local/bin/php vendor/bin/phpunit -c phpunit.mysql.xml --display-skipped`
- **Exit code:** `0`
- **Passed:** `97` / `97` tests
- **Failed:** `0`
- **Skipped:** `0`
- **Assertions:** `1506`

---

## 5. Hal yang Belum Dapat Dibuktikan

- **Concurrency melalui HTTP Server Runtime Nyata (Nginx / PHP-FPM / Reverb):** Harness ini menguji 2 proses PHP CLI terhadap MySQL nyata, belum menguji beban HTTP paralel melalui Nginx/PHP-FPM + koneksi WebSocket Reverb aktif bersamaan.
- **Konkurensi `> 2` Proses / High-Volume Load:** Pengujian memakai 2 proses paralel per skenario; contention ekstrem puluhan proses bersamaan atau ratusan ribu transaksi belum diuji.
