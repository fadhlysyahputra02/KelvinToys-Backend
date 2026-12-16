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

## Konfigurasi CORS & Realtime Lokal

CORS dikonfigurasi di `config/cors.php` menggunakan daftar origin eksplisit dari environment variable `CORS_ALLOWED_ORIGINS` (dipisahkan koma), bukan wildcard `*`:

```env
CORS_ALLOWED_ORIGINS=http://localhost:3000
CORS_SUPPORTS_CREDENTIALS=true
SANCTUM_STATEFUL_DOMAINS=localhost,localhost:3000
```

Konfigurasi Reverb lokal menggunakan port `8081` (menghindari bentrok port `8080` yang umum dipakai phpMyAdmin) dan target IPv4 `127.0.0.1` untuk publish event dari Laravel:

```env
BROADCAST_CONNECTION=reverb
REVERB_SERVER_HOST=0.0.0.0
REVERB_SERVER_PORT=8081
REVERB_HOST=127.0.0.1
REVERB_PORT=8081
REVERB_SCHEME=http
```

## Menjalankan Server Lokal (3 Terminal)

Jalankan `php artisan config:clear` terlebih dahulu jika baru mengubah `.env`. Buka 3 terminal terpisah:

1. **Terminal 1 — REST API (`8000`):**
   - Untuk **Flutter Web** (`http://localhost:3000`) & **Android Emulator** (`http://10.0.2.2:8000`):
     ```bash
     php artisan serve --host=127.0.0.1 --port=8000
     ```
   - Jika juga menghubungkan **HP Android fisik** melalui Wi-Fi/LAN (`http://<IP-LAN-MAC>:8000`):
     ```bash
     php artisan serve --host=192.168.2.27 --port=8000
     ```
   *(Hindari `--host=localhost` di macOS karena sering hanya bind ke IPv6 `[::1]:8000` sehingga IPv4 `127.0.0.1` dan Android Emulator `10.0.2.2` gagal terhubung.)*

2. **Terminal 2 — WebSocket Realtime / Laravel Reverb (`8081`):**
   ```bash
   php artisan reverb:start --host=192.168.2.27 --port=8081
   ```

3. **Terminal 3 — Scheduler Expiry Hold (`app:release-expired-holds` tiap menit):**
   ```bash
   php artisan schedule:work
   ```

Uji endpoint health:

```bash
curl -s http://127.0.0.1:8000/api/v1/health
```

### Referensi URL Klien Lokal
- **Flutter Web:** API `http://localhost:8000/api/v1` · WebSocket `ws://localhost:8081`
- **Android Emulator:** API `http://10.0.2.2:8000/api/v1` · WebSocket `ws://10.0.2.2:8081`
- **Android Fisik (LAN):** API `http://<IP-LAN-MAC>:8000/api/v1` · WebSocket `ws://<IP-LAN-MAC>:8081`

### CLI Operasional & Pemeliharaan
- `php artisan app:create-admin` — membuat akun administrator awal secara interaktif.
- `php artisan app:audit-inventory-invariants` — pemeriksaan read-only saldo stok, ledger, booking, retur, dan refund.
- `php artisan app:release-expired-holds` — melepaskan hold draft yang kedaluwarsa secara manual.
- `php artisan app:reset-operational-data --keep-customers` — dry-run reset data transaksi lokal (tambahkan `--execute --confirm-database=kelvin_toys` untuk eksekusi; lihat [Catatan CLI Reset](docs/cli-reset-operational-data.md)).

## Menjalankan Pengujian

1. **Pengujian default (SQLite `:memory:` via `phpunit.xml`):**
   ```bash
   php artisan test
   ```
2. **Pengujian terhadap MySQL testing terpisah (`kelvin_toys_test` via `phpunit.mysql.xml` & `.env.testing.mysql`):**
   ```bash
   php artisan config:clear
   vendor/bin/phpunit -c phpunit.mysql.xml --display-skipped
   ```
   - `phpunit.xml` menggunakan SQLite `:memory:` sebagai default dan menimpa `DB_CONNECTION`/`DB_DATABASE` dari `.env`.
   - `phpunit.mysql.xml` menetapkan `APP_ENV=testing.mysql` tanpa hardcode `DB_CONNECTION`/`DB_DATABASE` sehingga Laravel memuat `.env.testing.mysql`.
   - `tests/TestCase.php` menerapkan *fail-fast guard*: pengujian akan langsung gagal jika `configurationIsCached()` aktif atau jika koneksi MySQL aktif tidak mengarah ke `kelvin_toys_test`.

Atau khusus feature test health:

```bash
php artisan test tests/Feature/Api/V1/HealthTest.php
```

> Catatan Penting Pengujian:
> - Endpoint `GET /api/v1/health` **tidak memeriksa kesiapan database**.
> - Test SQLite melewati test concurrency/locking khusus MySQL; verifikasi transaksi, locking, dan CSRF aktif (`APP_ENV=testing.mysql`) dijalankan pada suite `kelvin_toys_test` di atas.

## Dokumentasi Terkait

- [Aturan Bisnis & Poin Belum Final](docs/business-rules.md)
- [Kontrak API & Konvensi Dasar](docs/api-contract.md)
- [Rencana Implementasi per Modul](docs/implementation-plan.md)
- [Catatan CLI Reset Data Operasional](docs/cli-reset-operational-data.md)
- [Laporan QA Backend](docs/qa-backend-report.md) & [Kesiapan Deployment](docs/deployment-readiness.md)
