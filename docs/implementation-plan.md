# Rencana Implementasi per Modul — Kelvin Toys

Urutan implementasi disusun bertahap agar setiap fondasi teruji sebelum membangun fitur di atasnya.

## Tahap 1: Fondasi Backend (Selesai pada Fase Ini)
- Inisialisasi Laravel + konfigurasi `.env.example` tanpa secret.
- Konfigurasi `.gitignore` untuk file sensitif.
- Konfigurasi CORS dengan daftar origin eksplisit.
- Endpoint `GET /api/v1/health` + feature test.
- Dokumentasi awal (`README.md`, `business-rules.md`, `api-contract.md`, `implementation-plan.md`).

## Tahap 2: Autentikasi, Role, & Manajemen Sesi
- Skema `users` dengan role (`administrator`, `sales`) dan status aktif.
- Desain dan implementasi autentikasi aman untuk Flutter Android & Flutter Web.
- Penegakan aturan sesi:
  - `sales`: single active session (login baru mencabut sesi lama).
  - `administrator`: multi-session diperbolehkan.
- Middleware otorisasi berbasis role & audit log login/logout.

## Tahap 3: Master Data (Produk, Harga, Modal, & Customer)
- Master produk berbasis `pcs` dengan konversi `pcs_per_dus`, harga jual `pcs` & `dus` terpisah, tanpa gambar/barcode.
- Pengelolaan akun `sales` dan master `customer` (dengan ID unik).
- Pengelolaan stok awal dan modal (menunggu konfirmasi final metode *moving weighted average*).
- Pembatasan akses ketat agar `sales` tidak dapat melihat modal atau mengubah master data/stok.

## Tahap 4: Pemesanan, Booking Stok, & Konkurensi
- Pembuatan dan konfirmasi pesanan oleh `sales`.
- Mekanisme booking stok atomik dengan locking database (`SELECT ... FOR UPDATE`) untuk mencegah overselling saat konfirmasi bersamaan.
- Pengujian modul booking stok wajib dijalankan terhadap **MySQL** (bukan hanya SQLite `:memory:`) menggunakan database testing yang terpisah dari database development dan production.
- Tampilan informasi booking untuk `sales` (hanya nama sales & jumlah, tanpa detail pesanan sales lain).
- Fitur revisi/pembatalan pesanan oleh `administrator` sebelum finalisasi.

## Tahap 5: Finalisasi, Pembayaran Lunas, & Invoice
- Finalisasi pesanan oleh `administrator` (mengurangi stok & menyelesaikan booking secara atomik).
- Diskon per item oleh `administrator` (setelah jenis diskon difinalisasi).
- Pembayaran lunas (`cash`, `transfer`, atau campuran).
- Snapshot harga pokok transaksi untuk integritas laporan historis.
- Endpoint data invoice (maksimal 15 item per halaman, ID transaksi internal tanpa nomor SI).

## Tahap 6: Retur & Laporan Laba Kotor
- Retur sebagian dengan pemeriksaan kondisi barang dan refund (barang rusak tidak masuk stok layak jual).
- Pembatalan/koreksi tercatat untuk transaksi final.
- Laporan laba kotor berdasarkan snapshot modal transaksi.
- Audit trail menyeluruh untuk seluruh perubahan sensitif.
