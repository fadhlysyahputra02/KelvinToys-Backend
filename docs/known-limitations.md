# Keterbatasan yang Diketahui (Kelvin Toys Backend)

1. **Koreksi Dokumen Posted:**
   - Penjualan final, retur `posted`, settlement refund, dan catatan inspeksi bersifat **immutable**. Belum tersedia fitur pembatalan atau koreksi dokumen retur/penjualan yang sudah diposting.
2. **Fitur di Luar Scope Saat Ini:**
   - Belum mendukung penukaran barang, retur tanpa barang kembali, goodwill refund/potongan tambahan di luar snapshot retur, cicilan refund, laporan laba bersih (biaya operasional/gaji), penilaian kerugian barang rusak, maupun job penghapusan data otomatis 3 bulan.
   - Belum ada export PDF/Excel di sisi backend (PDF invoice & bukti retur dirender oleh Flutter dari data terfilter backend).
3. **Keterbatasan Snapshot Data Lama:**
   - Penjualan yang difinalisasi sebelum migrasi `sales.sales_owner_name_snapshot` (Tahap 6A) tidak memiliki snapshot nama sales historis; endpoint invoice melakukan fallback ke nama user saat ini dengan `sales_name_is_snapshot: false`.
4. **Cakupan Uji Concurrency & Runtime:**
   - Test concurrency pada suite otomatis saat ini (`StockOperationTest`, `SalesReturnTest`, `InventoryAndCostTest`) berjalan sebagai simulasi sequential dalam 1 koneksi `RefreshDatabase`, bukan multi-koneksi paralel nyata pada server terpisah.
   - Runtime proses nyata (Nginx/PHP-FPM, Reverb, queue worker, scheduler cron, serta `ValidateCsrfToken` non-testing) belum diuji secara otomatis di suite PHPUnit.
5. **Keterbatasan Akses Realtime pada Socket Sesi Lama:**
   - Revalidasi `auth_version` dan `is_active` dilakukan saat `POST /broadcasting/auth` (subscribe/reconnect) dan pada setiap request REST API, tetapi koneksi WebSocket yang sudah terbuka sebelum sesi digantikan/dinonaktifkan **masih menerima event hingga disconnect**. Ini dicatat sebagai keterbatasan akses realtime yang masih terbuka (bukan tanpa risiko), meski payload event tidak memuat data customer, harga, maupun modal.
6. **Pagination `by-product` & Target Desain Belum Dibenchmark:**
   - Rekap laporan `GET /api/v1/admin/reports/by-product` menggabungkan hasil `GROUP BY product_id` penjualan dan retur lalu melakukan pagination di PHP. Target desain awal (~10.000 produk, `< 5` user bersamaan) maupun skala ratusan ribu transaksi **belum dibenchmark** dengan uji beban nyata.
