# Kelvin Toys — Backend API (Laravel)

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-%5E8.3-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/Database-MySQL-4479A1?logo=mysql&logoColor=white)
![Reverb](https://img.shields.io/badge/Realtime-Laravel%20Reverb-FF2D20)

Backend REST API untuk **Kelvin Toys**, sistem kasir dan manajemen stok toko mainan. API ini melayani frontend Flutter Android & Web di repository terpisah: [KelvinToys-Frontend](https://github.com/fadhlysyahputra02/KelvinToys-Frontend).

Sistemnya **multi-toko dalam satu database**: setiap admin adalah toko terpisah (`store_id`), data barang, stok, customer, pesanan, dan penjualan tiap toko terisolasi, dan toko baru dibuat lewat perintah CLI khusus.

## Modul & Fitur API

Semua endpoint berada di prefix `/api/v1`, dilindungi autentikasi Laravel Sanctum, validasi sesi aktif, dan middleware peran (`administrator`, `sales`, `warehouse`). Endpoint admin sensitif dilengkapi rate limiting.

- **Autentikasi & sesi** — login/logout, ganti password (mencabut sesi lain), akun sales hanya bisa login di satu perangkat (login di perangkat lain ditolak dengan pesan khusus).
- **Multi-toko** — isolasi data per `store_id`; pembuatan toko + admin pertamanya lewat CLI `app:create-store`.
- **Barang & stok** — CRUD barang dengan modal dan harga per pcs, riwayat perubahan modal, stok tersedia/terpesan/tidak layak jual, penerimaan stok, pergerakan stok, operasi stok (penyesuaian beralasan tercatat di audit log), soft delete barang.
- **Impor Excel** — impor barang massal dari file Excel dengan pencatatan batch impor.
- **Customer** — master customer per toko; perintah terjadwal menonaktifkan customer yang lebih dari 15 hari tanpa transaksi terakhir.
- **Pesanan & penjualan** — pesanan/booking sales, konfirmasi dan finalisasi admin menjadi penjualan, pembayaran, invoice, riwayat transaksi, reservasi/hold stok dengan pelepasan otomatis saat kedaluwarsa.
- **Retur** — retur penjualan dengan pemeriksaan barang, pengembalian dana, dan bukti retur.
- **Gudang** — akses stok qty-only untuk role gudang, penyesuaian stok beralasan + audit + notifikasi ke admin, checklist per item pesanan terkonfirmasi/final.
- **Notifikasi realtime** — notifikasi pesanan, stok menipis (di bawah 12 pcs), dan aktivitas gudang disiarkan via Laravel Reverb (WebSocket) dan tersimpan sebagai daftar notifikasi.
- **Laporan** — laporan admin atas penjualan dan retur.
- **Kelola user** — admin mengelola akun sales dan gudang (tambah, nonaktifkan, hapus).
- **Audit & integritas** — audit log perubahan penting, idempotency key untuk operasi kritis, perintah audit invarian stok.

## Teknologi

- **Laravel 13** (PHP ^8.3)
- **MySQL** sebagai database utama
- **Laravel Sanctum** untuk autentikasi API
- **Laravel Reverb** untuk notifikasi realtime WebSocket
- **OpenSpout** untuk impor Excel

## Menjalankan Secara Lokal

Prasyarat: PHP, Composer, dan MySQL terpasang.

```bash
composer install
cp .env.example .env
php artisan key:generate
# atur koneksi database dan Reverb di .env sesuai environment lokalmu
php artisan migrate
php artisan serve
```

Untuk notifikasi realtime, jalankan juga server Reverb:

```bash
php artisan reverb:start
```

Membuat toko baru beserta admin pertamanya:

```bash
php artisan app:create-store
```

Perintah operasional lain yang tersedia antara lain `app:create-admin`, `app:deactivate-inactive-customers`, `app:release-expired-holds`, dan `app:audit-inventory-invariants`.

Environment development dan production dijalankan terpisah (database dan konfigurasi sendiri-sendiri) agar uji coba tidak mengganggu data production.

## Struktur Proyek

```text
app/
  Console/Commands/   # buat toko/admin, nonaktifkan customer, audit stok, dll.
  Events/             # event realtime (notifikasi, ketersediaan stok)
  Http/Controllers/Api/V1/  # controller API per modul & peran
  Http/Middleware/    # penjaga peran dan validitas sesi
  Models/             # Store, Product, Order, Sale, SalesReturn, Stock*, dll.
  Services/           # logika bisnis (finalisasi, notifikasi, dll.)
routes/
  api.php             # seluruh endpoint /api/v1
  channels.php        # channel broadcast realtime
database/
  migrations/         # skema database
```

## Status

Backend aktif dikembangkan bersama frontend-nya, dengan environment dev dan production terpisah. Frontend: [KelvinToys-Frontend](https://github.com/fadhlysyahputra02/KelvinToys-Frontend).

---

Project ini bagian dari portofolio Syahputra, yang membuka jasa pembuatan aplikasi web & mobile — terutama sistem operasional seperti kasir/stok, manajemen sekolah, dan ujian online.
