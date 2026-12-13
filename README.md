# Kelvin Toys — Backend API (Tahap 1: Fondasi)

Backend REST API untuk aplikasi kasir dan persediaan toko mainan **Kelvin Toys**.
Frontend terpisah menggunakan **Flutter Android** dan **Flutter Web**.

## Versi Environment (Tahap 1)

| Komponen | Versi |
| --- | --- |
| PHP | 8.4.13 |
| Composer | 2.8.12 |
| Laravel Installer / Skeleton (`laravel/laravel`) | v13.10.1 |
| Laravel Framework (`laravel/framework`) | v13.30.1 |
| PHPUnit | 12.5.34 |
| MySQL Client | 9.6.0 (Homebrew, macOS) |
| MySQL Server | 9.6.0 (aktif pada `127.0.0.1:3306`) |

## Setup Lokal (macOS)

1. Salin file konfigurasi contoh jika `.env` belum ada:
   ```bash
   cp .env.example .env
   ```
2. Pasang dependency PHP:
   ```bash
   composer install
   ```
3. Generate application key:
   ```bash
   php artisan key:generate
   ```
4. Sesuaikan variabel environment pada `.env` (jangan pernah commit `.env` ke Git).

## Konfigurasi Database MySQL

Atur koneksi MySQL di `.env` menggunakan **user khusus aplikasi** (jangan gunakan `root` sebagai konfigurasi final aplikasi maupun production):

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=kelvin_toys
DB_USERNAME=kelvin_toys_app
DB_PASSWORD=
```

Contoh konfigurasi **production** wajib menggunakan user database khusus dengan hak akses terbatas hanya pada database production:

```env
APP_ENV=production
APP_DEBUG=false
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=kelvin_toys_prod
DB_USERNAME=kelvin_toys_prod_app
DB_PASSWORD=<gunakan-password-kuat-di-server>
```

Pastikan service MySQL lokal berjalan, database `kelvin_toys` sudah dibuat, dan user aplikasi memiliki hak akses hanya pada database tersebut sebelum menjalankan migrasi pada tahap berikutnya.

## Konfigurasi CORS

CORS dikonfigurasi di `config/cors.php` menggunakan daftar origin eksplisit dari environment variable `CORS_ALLOWED_ORIGINS` (dipisahkan koma), bukan wildcard `*`:

```env
CORS_ALLOWED_ORIGINS=http://localhost:3000,http://127.0.0.1:3000
CORS_SUPPORTS_CREDENTIALS=false
```

## Menjalankan Server Lokal

```bash
php artisan serve
```

Server default berjalan di `http://127.0.0.1:8000`.
Uji endpoint health:

```bash
curl -s http://127.0.0.1:8000/api/v1/health
```

## Menjalankan Pengujian

1. **Pengujian default (SQLite `:memory:` via `phpunit.xml`):**
   ```bash
   php artisan test
   ```
2. **Pengujian terhadap MySQL testing terpisah (`kelvin_toys_test` via `phpunit.mysql.xml` & `.env.testing.mysql`):**
   ```bash
   php artisan config:clear
   php artisan test --configuration=phpunit.mysql.xml
   ```
   - `phpunit.xml` tetap menggunakan SQLite `:memory:` sebagai default dan menimpa `DB_CONNECTION`/`DB_DATABASE` dari `.env` jika tidak dipisahkan.
   - `phpunit.mysql.xml` menetapkan `APP_ENV=testing.mysql` tanpa `DB_CONNECTION`/`DB_DATABASE` hardcode sehingga Laravel memuat `.env.testing.mysql`.
   - `tests/TestCase.php` menerapkan *fail-fast guard*: pengujian akan langsung gagal jika `configurationIsCached()` aktif atau jika koneksi MySQL aktif tidak mengarah ke `kelvin_toys_test`.

Atau khusus feature test health:

```bash
php artisan test tests/Feature/Api/V1/HealthTest.php
```

> Catatan Penting Pengujian:
> - Endpoint `GET /api/v1/health` **tidak memeriksa kesiapan database**.
> - Sesuai `phpunit.xml`, pengujian otomatis Tahap 1 menggunakan SQLite `:memory:` agar terisolasi dan tidak mengubah database lokal. **Test SQLite tahap ini belum membuktikan perilaku transaksi maupun locking MySQL.**
> - Test modul booking stok pada tahap berikutnya **wajib mencakup MySQL** dengan database testing terpisah dari database development maupun production (mis. `kelvin_toys_test`).

## Dokumentasi Terkait

- [Aturan Bisnis & Poin Belum Final](docs/business-rules.md)
- [Kontrak API & Konvensi Dasar](docs/api-contract.md)
- [Rencana Implementasi per Modul](docs/implementation-plan.md)
