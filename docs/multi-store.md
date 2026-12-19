# Multi-Toko

Kelvin Toys memakai satu database dengan pemisahan per toko (`store_id`).
Setiap admin terikat ke satu toko; akun sales yang dibuat admin otomatis
masuk toko admin tersebut. Data barang, pelanggan, pesanan, penjualan,
retur, stok, laporan, audit log, dan idempotency hanya terlihat oleh toko
pemiliknya. Kode barang dan nomor dokumen unik di dalam toko masing-masing,
sedangkan username login tetap unik global.

## Membuat toko baru (manual via CLI)

Toko baru tidak bisa dibuat dari aplikasi. Operator server menjalankan:

```bash
php artisan app:create-store
```

Perintah ini interaktif: nama toko, nama admin, username, lalu password
tersembunyi + konfirmasi. Toko dan admin pertamanya dibuat sekaligus.

Untuk admin tambahan di toko pertama (termasuk instalasi kosong):

```bash
php artisan app:create-admin
```

## Migrasi data lama

Migration `2026_12_20_000000_add_multi_store_support` membuat toko pertama
dengan nama dari `STORE_NAME` (fallback `Kelvin Toys`), memindahkan seluruh
data dan user lama ke toko pertama, lalu mengubah unik global menjadi unik
per toko. Nama toko pada invoice/struk sesudahnya diambil dari
`stores.name`, bukan lagi `STORE_NAME` global.

## Realtime

Channel Reverb bersifat per toko:
`private-store.{store_id}.inventory.updates` dan
`private-store.{store_id}.inventory.product.{product_id}`.
Otorisasi channel memeriksa toko pengguna yang login.

## Uji manual di dev

1. Deploy backend + frontend ke dev, jalankan migration.
2. Buat toko kedua: `php artisan app:create-store`.
3. Login sebagai admin toko kedua; buat barang dengan kode yang sama seperti
   toko pertama (harus berhasil) dan pastikan daftar barang/pelanggan/
   pesanan/laporan toko kedua kosong dari data toko pertama.
4. Login kembali sebagai admin toko pertama dan pastikan datanya utuh.
5. Baru deploy production setelah backup database.
