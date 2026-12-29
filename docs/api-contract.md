# Kontrak API & Konvensi Dasar — Kelvin Toys

## 1. Konvensi Umum

- **Base Path:** `/api/v1` (kecuali `/sanctum/csrf-cookie` bawaan Laravel Sanctum).
- **Format Pertukaran Data:** JSON (`Accept: application/json`, `Content-Type: application/json`).
- **CORS:** Mengizinkan origin eksplisit dari `CORS_ALLOWED_ORIGINS` dengan `CORS_SUPPORTS_CREDENTIALS=true` (tidak pernah memakai wildcard `*` dengan credentials). Header yang diizinkan mencakup `Accept`, `Authorization`, `Content-Type`, `X-Requested-With`, dan `X-XSRF-TOKEN`.
- **Representasi Nilai Domain (Acuan Tahap Lanjutan):**
  - Jumlah stok (`pcs`) selalu berupa **integer**.
  - Nilai uang menggunakan **fixed-point/decimal**, bukan float biner.

## 2. Konfigurasi Sesi, Cookie, & Token

| Komponen | Nilai Lokal (Development) | Nilai Production | Keterangan |
| --- | --- | --- | --- |
| `SANCTUM_STATEFUL_DOMAINS` | `localhost,localhost:3000,localhost:8080` | Domain frontend Web & API (HTTPS) | Jangan mencampur `localhost` dan `127.0.0.1` pada alur Web |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:3000,http://localhost:8080` | Origin HTTPS frontend Web | Daftar eksplisit dipisahkan koma |
| `CORS_SUPPORTS_CREDENTIALS` | `true` | `true` | Wajib `true` agar cookie sesi & `XSRF-TOKEN` terkirim |
| `SESSION_DRIVER` | `database` | `database` | Tabel `sessions` |
| `SESSION_LIFETIME` | `480` menit (8 jam) | Disesuaikan kebijakan | Masa berlaku sesi Web |
| `SESSION_DOMAIN` | `null` (host-only `localhost`) | Domain induk (mis. `.kelvintoys.com`) | Frontend & API berbagi domain induk di production |
| `SESSION_SECURE_COOKIE` | `false` (HTTP lokal) | `true` (HTTPS wajib) | Cookie sesi hanya dikirim lewat HTTPS di production |
| `SESSION_HTTP_ONLY` | `true` | `true` | Cookie sesi tidak dapat dibaca JavaScript |
| `SESSION_SAME_SITE` | `lax` | `lax` | Mendukung navigasi SPA & CSRF |
| `SANCTUM_TOKEN_EXPIRATION` | `1440` menit (24 jam) | Disesuaikan kebijakan | Token mobile memiliki masa berlaku eksplisit |

> Catatan `XSRF-TOKEN`: Cookie `XSRF-TOKEN` memang sengaja **non-HttpOnly** agar dapat dibaca oleh frontend Web dan dikirim kembali melalui header `X-XSRF-TOKEN` sesuai mekanisme CSRF Laravel Sanctum. Berbeda dengan cookie sesi (`laravel_session`) yang selalu `HttpOnly`.

## 3. Format Respons Standar

### Sukses

```json
{
  "success": true,
  "data": {}
}
```

### Error

```json
{
  "success": false,
  "error": {
    "code": "SESSION_REPLACED",
    "message": "Pesan ringkas error"
  }
}
```

Untuk `VALIDATION_ERROR` dan `USERNAME_TAKEN`, objek `error` juga menyertakan `details` berisi daftar error per field.

### Daftar Kode Error

| HTTP Status | `error.code` | Kapan Terjadi |
| --- | --- | --- |
| `422` | `VALIDATION_ERROR` | Payload request tidak valid (mis. field wajib kosong). |
| `422` | `USERNAME_TAKEN` | `username` sudah dipakai akun lain (unik global, lintas toko/role) saat membuat/mengedit akun karyawan (`POST/PATCH /api/v1/admin/employees`) atau membuat akun sales lama (`POST /api/v1/admin/sales`). `error.message` = `Username sudah terpakai.` dan `error.details.username[0]` sama. Edit karyawan tanpa ganti username tetap lolos. |
| `401` | `INVALID_CREDENTIALS` | `username` tidak ditemukan, password salah, atau akun nonaktif saat login (sengaja disamakan agar tidak membocorkan status akun). |
| `401` | `UNAUTHENTICATED` | Tidak ada sesi/token valid, atau token mobile sudah dicabut/kedaluwarsa. |
| `401` | `SESSION_REPLACED` | Sesi Web atau token mobile dicabut (reset/ganti password atau penonaktifan akun; `auth_version` tidak lagi cocok). |
| `409` | `SALES_ALREADY_LOGGED_IN` | Akun `sales` masih login di perangkat lain (token mobile aktif atau sesi Web aktif); login baru ditolak sampai perangkat utama logout atau sesinya kedaluwarsa. Administrator tidak dibatasi. |
| `401` | `ACCOUNT_DISABLED` | Akun dinonaktifkan saat sesi sebelumnya sudah terautentikasi. |
| `403` | `FORBIDDEN` | Role pengguna tidak diizinkan (mis. `sales` mengakses endpoint `/api/v1/admin/*`). |
| `404` | `NOT_FOUND` | Resource tidak ditemukan (mis. ID sales tidak ada atau target bukan akun `sales`). |
| `419` | `CSRF_TOKEN_MISMATCH` | CSRF token tidak valid, belum memanggil `/sanctum/csrf-cookie`, atau sesi Web kedaluwarsa. |
| `429` | `RATE_LIMITED` | Melebihi batas percobaan login (5/menit per `username+IP`) atau endpoint sensitif admin (30/menit). |

---

## 4. Daftar Endpoint Tahap 1 & 2

### `GET /api/v1/health`
Memeriksa kesiapan proses layanan API tanpa mengakses database dan tanpa mengekspos secret/konfigurasi internal.
- **Auth:** Publik.
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "service": "kelvin-toys-api",
      "status": "ok"
    }
  }
  ```

### `GET /api/v1/app-update`
Manifest update in-app Android, disusun dari konfigurasi `APP_UPDATE_*` di `.env` (lihat `.env.example` dan `config/app_update.php`). File APK di-hosting statis di `public/app-updates/` pada VPS dan tidak masuk repo.
- **Auth:** Publik (dicek aplikasi sebelum/sesudah login).
- **Rate Limit:** `60` permintaan/menit per IP.
- **Respons (`200 OK`)** bila belum ada rilis yang dikonfigurasi — bukan error:
  ```json
  {
    "success": true,
    "data": {
      "update_available": false,
      "platform": "android",
      "latest_version_code": null,
      "latest_version_name": null,
      "min_supported_version_code": null,
      "mandatory": false,
      "release_notes": null,
      "published_at": null,
      "downloads": {}
    }
  }
  ```
- **Respons (`200 OK`)** bila terkonfigurasi: `update_available: true`, `latest_version_code` (integer), `latest_version_name`, `min_supported_version_code` (integer; versi di bawahnya wajib update, `0` berarti tanpa batas minimum), `mandatory` (boolean), `release_notes`, `published_at` (ISO 8601), dan `downloads` per ABI (`armeabi-v7a`, `arm64-v8a`, `universal`) berisi `url`, `sha256`, dan `size_bytes`. Hanya entri ber-URL HTTPS dengan `sha256` hex 64 karakter dan `size_bytes` integer `>= 0` yang diterbitkan; entri tidak valid dan ABI tidak dikenal dibuang. Bila tidak ada unduhan valid, respons kembali ke bentuk `update_available: false` di atas.

### `GET /api/v1/realtime-config`
Konfigurasi realtime (Reverb) untuk klien yang sudah login. Klien mengambil `reverb_app_key` dari endpoint ini alih-alih menanamnya di build, supaya pindah server atau ganti key di `.env` server langsung diikuti klien tanpa build ulang. Nilai diambil dari konfigurasi server saat ini (`broadcasting.connections.reverb.key`, fallback `reverb.apps.apps.0.key`). Hanya app key (kunci publik klien WebSocket) yang dikembalikan; `REVERB_APP_SECRET` tidak pernah dikirim.
- **Auth:** Wajib login (`auth:sanctum` + `auth.session_valid`), semua role. Tamu menerima `401`.
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "reverb_app_key": "app-key-reverb-server-saat-ini"
    }
  }
  ```
  Bila key belum dikonfigurasi di server, `reverb_app_key` bernilai `null` (bukan error); klien melewatkan koneksi realtime.

### `GET /sanctum/csrf-cookie`
Menginisialisasi cookie sesi dan `XSRF-TOKEN` untuk klien Web sebelum melakukan `POST /api/v1/auth/web/login` atau `POST /api/v1/auth/logout`.
- **Auth:** Publik (Web).
- **Respons:** `204 No Content` dengan header `Set-Cookie`.

### `POST /api/v1/auth/web/login`
Login Web stateful menggunakan session cookie (`HttpOnly`). **Tidak** mengembalikan bearer token. Untuk `sales`, login ditolak `409 SALES_ALREADY_LOGGED_IN` bila masih ada sesi aktif di perangkat lain (token mobile belum kedaluwarsa atau sesi Web dalam `SESSION_LIFETIME`); browser yang sama boleh login ulang.
- **Auth:** Publik (Web, membutuhkan `X-XSRF-TOKEN` dari `/sanctum/csrf-cookie`).
- **Rate Limit:** `5` percobaan/menit per `username + IP`.
- **Request Body:**
  ```json
  {
    "username": "budi_sales",
    "password": "PasswordKuat123!"
  }
  ```
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "user": {
        "id": 2,
        "name": "Budi Sales",
        "username": "budi_sales",
        "role": "sales",
        "is_active": true,
        "created_at": "2026-12-13T13:50:00+00:00",
        "updated_at": "2026-12-13T13:50:00+00:00"
      }
    }
  }
  ```

### `POST /api/v1/auth/mobile/login`
Login Android menggunakan bearer token Sanctum. Untuk `sales`, login ditolak `409 SALES_ALREADY_LOGGED_IN` bila masih ada sesi aktif di perangkat lain; aplikasi yang sama yang membawa token aktifnya (`Authorization: Bearer ...`) boleh login ulang dan tokennya dirotasi.
- **Auth:** Publik.
- **Rate Limit:** `5` percobaan/menit per `username + IP`.
- **Request Body:**
  ```json
  {
    "username": "budi_sales",
    "password": "PasswordKuat123!",
    "device_name": "Xiaomi Redmi Note"
  }
  ```
  *(Field `device_name` bersifat opsional, hanya sebagai label perangkat.)*
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "token": "1|plainTextBearerToken...",
      "token_type": "Bearer",
      "expires_at": "2026-12-14T13:50:00+00:00",
      "user": {
        "id": 2,
        "name": "Budi Sales",
        "username": "budi_sales",
        "role": "sales",
        "is_active": true,
        "created_at": "2026-12-13T13:50:00+00:00",
        "updated_at": "2026-12-13T13:50:00+00:00"
      }
    }
  }
  ```

### `GET /api/v1/auth/me`
Mengambil profil pengguna yang sedang login. Memvalidasi `is_active` dan `auth_version` sesi/token.
- **Auth:** Protected (`auth:sanctum` + validasi sesi).
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "user": {
        "id": 2,
        "name": "Budi Sales",
        "username": "budi_sales",
        "role": "sales",
        "is_active": true,
        "created_at": "2026-12-13T13:50:00+00:00",
        "updated_at": "2026-12-13T13:50:00+00:00"
      }
    }
  }
  ```

### `POST /api/v1/auth/logout`
Mengakhiri sesi/token saat ini saja (pada `administrator`, sesi lain tetap aktif; pada `sales`, logout membebaskan kunci satu perangkat sehingga perangkat lain bisa login). Sesi basi yang sudah dicabut mendapat `401 SESSION_REPLACED` dan tidak mencabut sesi aktif.
- **Auth:** Protected (`auth:sanctum` + validasi sesi; untuk Web membutuhkan `X-XSRF-TOKEN`).
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "message": "Berhasil keluar dari sesi."
    }
  }
  ```

---

## 5. Endpoint Administrator (`/api/v1/admin/sales`)

Seluruh endpoint di bawah ini **wajib** `role = administrator` dan dilindungi rate limiter `30` request/menit.

### `GET /api/v1/admin/sales`
Menampilkan daftar akun `sales` dengan pagination.
- **Query Params (opsional):**
  - `per_page` (`1`–`100`, default `15`)
  - `page` (default `1`)
  - `search` (pencarian pada `name` atau `username`)
  - `is_active` (`0` / `1` / `true` / `false`)
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "items": [
        {
          "id": 2,
          "name": "Budi Sales",
          "username": "budi_sales",
          "role": "sales",
          "is_active": true,
          "created_at": "2026-12-13T13:50:00+00:00",
          "updated_at": "2026-12-13T13:50:00+00:00"
        }
      ],
      "pagination": {
        "current_page": 1,
        "per_page": 15,
        "total": 1,
        "last_page": 1
      }
    }
  }
  ```

### `POST /api/v1/admin/sales`
Membuat akun `sales` baru (`role` selalu ditetapkan `sales` oleh server).
- **Request Body:**
  ```json
  {
    "name": "Budi Sales",
    "username": "budi_sales",
    "password": "PasswordKuat123!",
    "is_active": true
  }
  ```
- **Respons (`201 Created`):** `{ "success": true, "data": { "user": { ... } } }`
- **Username duplikat:** ditolak `422 USERNAME_TAKEN` dengan pesan `Username sudah terpakai.` (username unik global).

### `PATCH /api/v1/admin/sales/{id}`
Memperbarui nama tampilan akun `sales`.
- **Request Body:**
  ```json
  {
    "name": "Budi Santoso"
  }
  ```
- **Respons (`200 OK`):** `{ "success": true, "data": { "user": { ... } } }`

### `PATCH /api/v1/admin/sales/{id}/status`
Mengaktifkan atau menonaktifkan akun `sales`. Penonaktifan (`is_active: false`) menaikkan `auth_version` dan mencabut seluruh token aktif akun tersebut.
- **Request Body:**
  ```json
  {
    "is_active": false
  }
  ```
- **Respons (`200 OK`):** `{ "success": true, "data": { "user": { ... } } }`

### `POST /api/v1/admin/sales/{id}/reset-password`
Mereset password akun `sales`, menaikkan `auth_version`, dan mencabut seluruh sesi Web serta token mobile yang sedang aktif.
- **Request Body:**
  ```json
  {
    "password": "PasswordBaru123!"
  }
  ```
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "message": "Password akun sales berhasil direset dan seluruh sesi aktif telah dicabut."
    }
  }
  ```


---

## 6. Endpoint Master Barang (Tahap 3A)

> **Catatan:** Modul **stok**, **modal**, dan **peringatan harga di bawah modal** belum tersedia pada Tahap 3A (*deferred* ke tahap persediaan/modal).

### `GET /api/v1/products`
Menampilkan daftar barang dengan pagination. `sales` hanya menerima barang aktif (`is_active = true`); `administrator` dapat memfilter `is_active`.
- **Auth:** Protected (`auth:sanctum` + validasi sesi).
- **Query Params (opsional):**
  - `per_page` (`1`–`100`, default `25`)
  - `page` (default `1`)
  - `search` (cari berdasarkan `item_code` atau `name`; prioritas: exact `item_code` -> prefix `item_code` -> kecocokan nama)
  - `is_active` (`0` / `1` / `true` / `false` — hanya berlaku untuk `administrator`)
  - `sort_by` (whitelist: `item_code`, `name`, `selling_price_piece`, `selling_price_box`, `created_at`, `updated_at`; default `name`)
  - `sort_dir` (`asc` | `desc`; default `asc`)
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "items": [
        {
          "id": 1,
          "item_code": "KT-001",
          "name": "Mobil Remote Control",
          "pieces_per_box": 12,
          "selling_price_piece": "45000.50",
          "selling_price_box": "510000.00",
          "is_active": true,
          "version": 1,
          "created_at": "2026-12-13T15:20:00+00:00",
          "updated_at": "2026-12-13T15:20:00+00:00"
        }
      ],
      "pagination": {
        "current_page": 1,
        "per_page": 25,
        "total": 1,
        "last_page": 1
      }
    }
  }
  ```

### `GET /api/v1/products/{id}`
Menampilkan detail satu barang. Jika barang nonaktif, `sales` menerima `404 NOT_FOUND`, sedangkan `administrator` tetap dapat melihatnya.
- **Auth:** Protected (`auth:sanctum` + validasi sesi).
- **Respons (`200 OK`):** `{ "success": true, "data": { "product": { ... } } }`

### `GET /api/v1/admin/products/similar-candidates`
Memeriksa kandidat nama barang yang sama/mirip secara eksplisit.
- **Auth:** `administrator` (`rate limit` 30/menit).
- **Query Params:** `name` (wajib, min 2 karakter), `exclude_id` (opsional, untuk mengecualikan produk yang sedang diedit).
- **Respons (`200 OK`):** `{ "success": true, "data": { "candidates": [ { "id": 1, "item_code": "KT-001", "name": "...", "is_active": true } ] } }`

### `POST /api/v1/admin/products`
Membuat barang baru. `item_code` dinormalisasi menjadi huruf kapital tanpa spasi tepi.
- **Auth:** `administrator`.
- **Request Body:**
  ```json
  {
    "item_code": "KT-001",
    "name": "Mobil Remote Control",
    "pieces_per_box": 12,
    "selling_price_piece": "45000.50",
    "selling_price_box": "510000.00",
    "is_active": true,
    "acknowledge_similar_name": false
  }
  ```
- **Respons Sukses (`201 Created`):** `{ "success": true, "data": { "product": { ... } } }`
- **Respons Konfirmasi Nama Mirip (`422`):** `error.code = "SIMILAR_NAME_CONFIRMATION_REQUIRED"` dengan `error.details.candidates`.

### `PATCH /api/v1/admin/products/{id}`
Memperbarui data barang dengan *optimistic concurrency* (`version` wajib).
- **Auth:** `administrator`.
- **Request Body:** `version` (wajib integer `>= 1`), plus field opsional yang diubah (`item_code`, `name`, `pieces_per_box`, `selling_price_piece`, `selling_price_box`, `acknowledge_similar_name`).
- **Respons Sukses (`200 OK`):** `{ "success": true, "data": { "product": { ... } } }` (dengan `version` bertambah +1 jika ada perubahan).
- **Respons Konflik (`409 Conflict`):** `error.code = "VERSION_CONFLICT"` dengan `error.details.current_version` dan `error.details.current_product`.

### `PATCH /api/v1/admin/products/{id}/status`
Mengaktifkan atau menonaktifkan barang (`is_active`) dengan *optimistic concurrency* (`version` wajib).
- **Auth:** `administrator`.
- **Request Body:** `{ "version": 1, "is_active": false }`
- **Respons Sukses (`200 OK`):** `{ "success": true, "data": { "product": { ... } } }`

---

## 7. Endpoint Master Customer Langganan (Tahap 3B)

> **Catatan:** Modul pesanan, histori pembelian, dan retensi transaksi belum dibuat pada Tahap 3B.

### `GET /api/v1/customers`
Menampilkan daftar customer langganan dengan pagination. `sales` hanya menerima customer aktif (`is_active = true`); `administrator` dapat memfilter `is_active`.
- **Auth:** Protected (`auth:sanctum` + validasi sesi).
- **Query Params (opsional):** `per_page` (`1`–`100`, default `25`), `page`, `search` (pencarian `name`), `is_active` (khusus `administrator`), `sort_by` (whitelist: `id`, `name`, `created_at`, `updated_at`; default `name`), `sort_dir` (`asc` | `desc`; default `asc`).
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "items": [
        {
          "id": 1,
          "name": "Toko Mainan Jaya",
          "is_active": true,
          "version": 1,
          "created_at": "2026-12-13T16:00:00+00:00",
          "updated_at": "2026-12-13T16:00:00+00:00"
        }
      ],
      "pagination": {
        "current_page": 1,
        "per_page": 25,
        "total": 1,
        "last_page": 1
      }
    }
  }
  ```

### `GET /api/v1/customers/{id}`
Menampilkan detail customer langganan. Jika customer nonaktif, `sales` menerima `404 NOT_FOUND`, sedangkan `administrator` tetap dapat melihatnya.

### `GET /api/v1/admin/customers/similar-candidates`
Memeriksa kandidat nama customer yang sama/mirip secara eksplisit (`name` min 2 karakter, opsional `exclude_id`).
- **Auth:** `administrator`.
- **Respons (`200 OK`):** `{ "success": true, "data": { "candidates": [ { "id": 1, "name": "Toko Mainan Jaya", "is_active": true } ] } }`

### `POST /api/v1/admin/customers`
Membuat customer langganan baru. `name` di-trim dan spasi berulang dinormalisasi menjadi satu spasi.
- **Auth:** `administrator`.
- **Request Body:** `{ "name": "Toko Mainan Jaya", "is_active": true, "acknowledge_similar_name": false }`
- **Respons (`201 Created`):** `{ "success": true, "data": { "customer": { ... } } }`
- **Respons Konfirmasi Nama Mirip (`422`):** `error.code = "SIMILAR_NAME_CONFIRMATION_REQUIRED"` dengan `error.details.candidates` (termasuk `id` dan `is_active`).

### `PATCH /api/v1/admin/customers/{id}`
Memperbarui nama customer dengan *optimistic concurrency* (`version` wajib).
- **Auth:** `administrator`.
- **Request Body:** `{ "version": 1, "name": "Toko Mainan Jaya Abadi", "acknowledge_similar_name": false }`
- **Respons (`200 OK`):** `{ "success": true, "data": { "customer": { ... } } }`
- **Respons Konflik (`409 Conflict`):** `error.code = "VERSION_CONFLICT"` dengan `error.details.current_version` dan `error.details.current_customer`.

### `PATCH /api/v1/admin/customers/{id}/status`
Mengaktifkan atau menonaktifkan customer (`is_active`) dengan *optimistic concurrency* (`version` wajib).
- **Auth:** `administrator`.
- **Request Body:** `{ "version": 1, "is_active": false }`
- **Respons (`200 OK`):** `{ "success": true, "data": { "customer": { ... } } }`

---

## 8. Endpoint Persediaan, Penerimaan Stok, & Modal Terbaru (Tahap 4A)

> **Catatan:** Modul **booking/pesanan**, **barang rusak/penyesuaian stok**, **retur**, dan **laporan laba** belum dibuat pada Tahap 4A.

### `GET /api/v1/inventory/products` & `GET /api/v1/inventory/products/{id}`
Ringkasan stok produk (paginated, default `per_page=25`, maks `100`).
- **Auth:** Protected (`auth:sanctum` + validasi sesi).
- **`sales`:** Hanya melihat barang aktif (`is_active = true`, `404` untuk nonaktif), menerima `sellable_stock` tanpa field modal (`latest_cost_piece`).
- **`administrator`:** Melihat barang aktif/nonaktif beserta `sellable_stock`, `latest_cost_piece` (`nullable` decimal string), `has_stock_history`, dan `version`.

### `POST /api/v1/admin/inventory/initial-stock` & `POST /api/v1/admin/inventory/restock`
Mencatat dokumen penerimaan barang layak jual (`initial_stock` satu kali per produk yang belum memiliki histori; `restock` menambah stok layak jual).
- **Auth:** `administrator`.
- **Request Body:**
  ```json
  {
    "idempotency_key": "restock-20261214-001",
    "notes": "Penerimaan supplier",
    "acknowledge_zero_cost": false,
    "acknowledge_below_cost": false,
    "items": [
      {
        "product_id": 1,
        "input_quantity": 3,
        "input_unit": "box",
        "expected_pieces_per_box": 12,
        "unit_cost_piece": "10200.00",
        "set_as_latest_cost": true
      }
    ]
  }
  ```
- **Aturan Konversi & Pembulatan:** `total_pieces = input_quantity * snapshot_pieces_per_box` (untuk `box`). `line_total_cost = unit_cost_piece * total_pieces` dihitung dengan `BigDecimal` dan dibulatkan *half-up* 2 desimal.
- **Respons:** `201 Created` (`idempotent_replay: false`) atau `200 OK` (`idempotent_replay: true` jika `idempotency_key` dan payload sama).
- **Error Khusus:** `409 IDEMPOTENCY_CONFLICT`, `409 PIECES_PER_BOX_CONFLICT`, `422 INITIAL_STOCK_NOT_ALLOWED`, `422 ZERO_COST_CONFIRMATION_REQUIRED`, `422 BELOW_COST_CONFIRMATION_REQUIRED`.

### `GET /api/v1/admin/inventory/receipts` & `GET /api/v1/admin/inventory/receipts/{id}`
Daftar paginated dan detail dokumen penerimaan (`stock_receipts` bersifat *immutable*; `PATCH`/`PUT`/`DELETE` mengembalikan `405`).
- **Filter `receipts`:** `type` (`initial_stock` | `restock`), `product_id`, `date_from`, `date_to`, `per_page`.

### `GET /api/v1/admin/inventory/movements`
Riwayat pergerakan stok sebagai daftar **event** (paginated;
`pagination.total` menghitung event). Pasangan ledger
`transfer_out`/`transfer_in` satu transfer digabung menjadi satu
event `type`/`movement_type` = `transfer` berlabel `Transfer stok`
— tidak lagi dua baris +qty/-qty. Detail kontrak event ada di
bagian **Riwayat pergerakan stok** di bawah.
- **Filter:** `product_id`, `stock_location_id`, `movement_type`
  (`transfer`/`transfer_out`/`transfer_in` ketiganya memilih event
  transfer gabungan), `stock_bucket`, `reference_type`,
  `reference_id`, `date_from`, `date_to`, `per_page`.

### `PATCH /api/v1/admin/products/{id}/cost`
Mengubah `latest_cost_piece` secara manual tanpa mengubah `sellable_stock` atau harga jual (`version` wajib untuk *optimistic concurrency*).
- **Request Body:** `{ "version": 1, "latest_cost_piece": "14000.00", "reason": "Kenaikan harga supplier", "acknowledge_zero_cost": false, "acknowledge_below_cost": false }`
- **Respons:** `200 OK` dengan ringkasan admin produk, atau `409 VERSION_CONFLICT` / `422 ZERO_COST_CONFIRMATION_REQUIRED` / `422 BELOW_COST_CONFIRMATION_REQUIRED`.

### `GET /api/v1/admin/products/{id}/cost-history`
Riwayat perubahan modal per produk (paginated).

---

## 9. Endpoint Create Barang Terpadu (`POST /api/v1/admin/products/unified`)

Endpoint orkestrasi untuk membuat barang baru beserta modal opsional dan stok awal opsional dalam satu transaksi database atomik (mempertahankan `POST /api/v1/admin/products` untuk kompatibilitas backward).
- **Auth:** `administrator`.
- **Idempotency:** Wajib `idempotency_key` (scoped per `actor_id` + `operation`), dicek sebelum validasi keunikan `item_code`.
- **Respons:** `201 Created` (`idempotent_replay: false`) atau `200 OK` (`idempotent_replay: true`), mengembalikan `data.product` (`toAdminInventoryArray()`) dan `data.receipt` (`null` jika tanpa stok awal).
- **Catatan Keamanan Edit Produk:** `PATCH /api/v1/admin/products/{id}` menolak secara eksplisit (`prohibited` -> `422 VALIDATION_ERROR`) field `sellable_stock`, `stock`, `latest_cost_piece`, dan `has_stock_history`.

---

## 10. Endpoint Hapus Barang Terbatas (`DELETE /api/v1/admin/products/{id}`)

- **Auth:** `administrator` (`sales` ditolak `403 FORBIDDEN`).
- **Mekanisme:** **Hard delete permanen** untuk produk belum dipakai; setelah dihapus, `item_code` dapat digunakan kembali dengan ID baru.
- **Request Body:** `{ "version": 1 }` (wajib integer `>= 1`).
- **Eligibility (diperiksa atomik dengan `lockForUpdate()`):**
  - Ditolak (`422 PRODUCT_DELETE_BLOCKED`) jika `sellable_stock != 0`, `has_stock_history = true`, atau terdapat record `stock_receipt_items` / `stock_movements`.
  - Relasi pendukung `product_cost_histories` (jika ada tanpa histori stok) dibersihkan dalam transaksi yang sama, sementara `audit_logs` tetap dipertahankan secara independen.
- **Respons Sukses (`200 OK`):** `{ "success": true, "data": { "deleted": true, "id": 10, "item_code": "BNK-02" } }`
- **Error Konflik (`409 VERSION_CONFLICT`):** jika `version` tidak cocok.
- **Replay Idempotency Produk Terhapus (`410 IDEMPOTENCY_RESOURCE_DELETED`):** jika `idempotency_key` create lama di-replay setelah produk dihapus.

---

## 11. Endpoint Stok Tidak Layak Jual & Penyesuaian Fisik (Tahap 4B)

- **Auth:** `administrator` (`sales` ditolak `403 FORBIDDEN`; respons `sales` pada `/inventory/products*` tidak menyertakan `unsellable_stock`).
- **Endpoints:**
  - `POST /api/v1/admin/inventory/operations/mark-unsellable` (`-sellable`, `+unsellable`, 2 movement berpasangan)
  - `POST /api/v1/admin/inventory/operations/receive-unsellable` (`+unsellable`)
  - `POST /api/v1/admin/inventory/operations/restore-sellable` (`-unsellable`, `+sellable`, 2 movement berpasangan)
  - `POST /api/v1/admin/inventory/operations/write-off-unsellable` (`-unsellable`)
  - `POST /api/v1/admin/inventory/operations/adjust` (koreksi fisik `pcs` pada `sellable` atau `unsellable`, wajib `expected_version` & `expected_system_balance`; `delta=0` mencatat `no_op: true` tanpa movement)
  - `GET /api/v1/admin/inventory/operations` & `GET /api/v1/admin/inventory/operations/{id}`
- **Kontrak lengkap:** Lihat [`docs/frontend-stock-condition-handoff.md`](frontend-stock-condition-handoff.md).

---

## 12. Endpoint Pesanan & Booking Stok (Tahap 5A)

- **Lifecycle:** `draft` -> `confirmed` (menambah `reserved_stock`, `available_stock = sellable_stock - reserved_stock`) -> `cancelled` (melepaskan booking).
- **Endpoints:**
  - `GET /api/v1/orders`, `GET /api/v1/orders/{id}`, `POST /api/v1/orders`, `PATCH /api/v1/orders/{id}`, `POST /api/v1/orders/{id}/confirm`
  - `PATCH /api/v1/admin/orders/{id}` (revisi confirmed oleh admin), `POST /api/v1/admin/orders/{id}/cancel` (pembatalan oleh admin)
  - `DELETE /api/v1/orders/{id}` (hapus draft milik sales sendiri), `DELETE /api/v1/admin/orders/{id}` (hapus draft oleh admin utama toko sendiri). Hanya status `draft`; terkonfirmasi/final ditolak `422 INVALID_ORDER_STATUS`, sales lain `403`, toko lain `404`. Hold aktif dilepas, stok fisik tidak berkurang, audit log `order.draft_deleted` mencatat pelaku, waktu, dan nomor draft. Draft terhapus (soft delete) tidak tampil di daftar/detail dan tidak bisa dikonfirmasi.
  - `GET /api/v1/products/{id}/bookings` (ringkasan booking `sales_name` & `reserved_pieces` tanpa detail customer/harga/order sales lain)
- **Kontrak lengkap:** Lihat [`docs/frontend-orders-reservation-handoff.md`](frontend-orders-reservation-handoff.md).

---

## 13. Auto Temporary Stock Hold & Realtime Broadcasting (Revisi Terarah)

- **Rumus Ketersediaan:** `available_stock = sellable_stock - reserved_stock - temp_reserved_stock` (hold expired tidak dihitung walau cleanup scheduler belum berjalan).
- **Endpoints Live Hold:**
  - `PUT /api/v1/orders/{id}/hold-line` (desired quantity absolut; `0` = hapus line & lepas hold)
  - `POST /api/v1/orders/{id}/hold/heartbeat` (perpanjang `expires_at` hold aktif tanpa mengubah `version`/`hold_revision`)
  - `POST /api/v1/orders/{id}/hold/release` (lepas hold tanpa menghapus draft; cek `hold_revision`)
  - `POST /api/v1/orders/{id}/hold/reacquire` (ambil ulang hold setelah expired)
- **Broadcasting:** `POST /broadcasting/auth` (cookie Web + CSRF atau Bearer Android), private channels `private-inventory.updates` dan `private-inventory.product.{productId}`, event `.inventory.availability_changed` (hanya `product_id`, `inventory_revision`, `reason`, `server_time`).
- **Kontrak lengkap:** Lihat [`docs/frontend-live-hold-handoff.md`](frontend-live-hold-handoff.md).

---

## 14. Endpoint Review & Finalisasi Penjualan (Tahap 5B)

- **Endpoints:**
  - `POST /api/v1/admin/orders/{id}/finalize-preview` (`administrator` saja, read-only + `preview_fingerprint`)
  - `POST /api/v1/admin/orders/{id}/finalize` (`administrator` saja, idempotent, diskon nominal per baris, pembayaran lunas `cash` | `transfer` | `mixed`, snapshot modal & profit)
  - `GET /api/v1/sales` & `GET /api/v1/sales/{id}` (`sales` hanya melihat miliknya tanpa field modal/profit)
- **Kontrak lengkap:** Lihat [`docs/frontend-finalization-handoff.md`](frontend-finalization-handoff.md).

---

## 15. Endpoint Data Invoice & Aktivitas Invoice (Tahap 6A)

- **Auth:** `administrator` saja (`sales` ditolak `403 FORBIDDEN`).
- **Endpoints:**
  - `GET /api/v1/admin/sales/{id}/invoice` (mengambil payload invoice final dari snapshot tanpa nomor SI, tanpa modal/HPP/profit, dan seluruh item terurut deterministik)
  - `GET /api/v1/admin/orders/{id}/invoice` (lookup berdasarkan `order_id`; mengembalikan `422 ORDER_NOT_FINALIZED` jika belum final)
  - `POST /api/v1/admin/sales/{id}/invoice-events` (audit aksi `print_requested` | `download_requested` dengan `physical_print_confirmed: false`)
- **Kontrak lengkap:** Lihat [`docs/frontend-invoice-handoff.md`](frontend-invoice-handoff.md).

---

## 16. Endpoint Retur Penjualan, Refund Manual, & Pemeriksaan Barang (Tahap 6B)

- **Auth:** Mutasi & bukti retur khusus `administrator`; `GET /api/v1/returns*` tersedia bagi `sales` (miliknya saja, tanpa modal/HPP).
- **Endpoints:**
  - `GET /api/v1/admin/returns/returnable-sales` & `GET /api/v1/admin/sales/{id}/returnable`
  - `POST /api/v1/admin/sales/{id}/returns/preview` & `POST /api/v1/admin/sales/{id}/returns`
  - `GET /api/v1/returns` & `GET /api/v1/returns/{id}`
  - `POST /api/v1/admin/returns/{id}/refund` & `POST /api/v1/admin/returns/{id}/inspect`
  - `GET /api/v1/admin/returns/{id}/receipt` (`document_title: "Bukti Retur"`, tanpa modal/HPP)
- **Kontrak lengkap:** Lihat [`docs/frontend-returns-handoff.md`](frontend-returns-handoff.md).

---

## 17. Endpoint Laporan Penjualan, Pembayaran/Refund, & Laba Kotor (Tahap 7A)

- **Auth:** `administrator` saja (`sales` ditolak `403 FORBIDDEN`).
- **Endpoints:**
  - `GET /api/v1/admin/reports/summary` (ringkasan laba kotor, pergerakan pembayaran/refund, dan `current_pending_refunds`)
  - `GET /api/v1/admin/reports/trends` (`grouping=day|month`)
  - `GET /api/v1/admin/reports/by-sales` (rekap per `sales_owner_id`)
  - `GET /api/v1/admin/reports/by-product` (rekap per `product_id` stabil, paginated)
  - `GET /api/v1/admin/reports/sales` & `GET /api/v1/admin/reports/returns` (detail paginated)
- **Kontrak lengkap:** Lihat [`docs/frontend-reports-handoff.md`](frontend-reports-handoff.md).

---

## 18. Endpoint Request Recovery Lookup (Jaringan Terputus)

- **Endpoint:** `GET /api/v1/recovery/operations?operation={operation}&idempotency_key={key}` (`auth:sanctum`, `auth.session_valid`, `throttle:recovery-lookup`).
- **Actor & Role Scope:** Hanya mengembalikan riwayat milik actor yang sedang login tanpa modal/HPP untuk role `sales`; operasi khusus admin ditolak `403 FORBIDDEN` bila dipanggil `sales`.
- **Status:** `succeeded` | `resource_deleted` | `expired` | `unknown` (`safe_to_assume_not_processed: false`).
- **Kontrak lengkap & matriks seluruh mutasi:** Lihat [`docs/frontend-recovery-handoff.md`](frontend-recovery-handoff.md).

---

## 19. Checklist, Admin Gudang, Transfer & Riwayat Stok

Role `warehouse` (gudang lama) **dihapus**. Role tersisa:
`administrator` (admin utama), `admin_gudang`, `sales`. Checklist
akses karyawan hanya `sales` dan/atau `admin_gudang`.

- **Endpoint lama ditolak:** `ANY /api/v1/admin/warehouse-users/{any?}`
  dan `ANY /api/v1/warehouse/products/{any?}` mengembalikan
  `410` dengan `error.code = ROLE_WAREHOUSE_REMOVED` (setelah
  autentikasi). Akun manual ber-role/access `warehouse` tidak punya
  akses apa pun (`accesses: []`).
- **Migrasi akun lama:** akun `warehouse` diubah menjadi
  `admin_gudang`; bila store punya gudang luar aktif, ditugaskan ke
  yang pertama (id terkecil) kecuali sudah terikat gudang luar aktif
  yang valid. Bila store belum punya gudang luar aktif, akun menjadi
  `admin_gudang` **belum terikat** (`admin_gudang_unbound: true`,
  `stock_location_id: null`) dan ditolak `403
  ADMIN_GUDANG_LOCATION_REQUIRED` untuk checklist/stok/riwayat sampai
  admin utama menugaskan lewat `PATCH /api/v1/admin/employees/{id}`
  `{stock_location_id}`. Akses `sales` yang sudah ada dipertahankan.
- **Akun karyawan multi-akses (admin saja):**
  `GET/POST /api/v1/admin/employees`,
  `PATCH /api/v1/admin/employees/{id}` (`name?`, `username?`,
  `accesses?` subset `sales`/`admin_gudang`, `stock_location_id?`,
  `is_active?`), `POST .../{id}/reset-password`, `DELETE .../{id}`.
  Buat baru akses `admin_gudang` wajib `stock_location_id` gudang
  luar aktif store sendiri (`422 STOCK_LOCATION_REQUIRED` /
  `STOCK_LOCATION_INVALID`); tanpa akses itu `stock_location_id`
  disimpan `null`. Payload user: `role`, `accesses`,
  `stock_location_id`, `stock_location`, `admin_gudang_unbound`.
  Username unik global: buat/edit dengan username milik user lain
  ditolak `422 USERNAME_TAKEN` (`Username sudah terpakai.`, detail di
  `error.details.username`); edit tanpa ganti username tetap lolos.
- **Checklist:** jalur kanonis `GET /api/v1/checklists`,
  `GET /api/v1/checklists/{orderId}`,
  `PATCH /api/v1/checklists/{orderId}/items/{itemId}` (`is_checked`),
  `POST /api/v1/checklists/{orderId}/complete`,
  `POST /api/v1/checklists/{orderId}/reopen`; alias lama
  `/api/v1/warehouse/checklists/...` tetap jalan dengan otorisasi
  yang sama. Admin utama melihat & memutasi **semua lokasi**;
  `admin_gudang` hanya gudang luar yang ditugaskan (item lokasi lain
  `404`). Complete/reopen admin utama wajib `stock_location_id` bila
  pesanan punya lebih dari satu checklist lokasi (`422
  CHECKLIST_LOCATION_REQUIRED`); satu lokasi boleh dihilangkan.
  Grup checklist menyertakan `can_mutate`, `stock_deducted`,
  `stock_deducted_at`, `stock_deducted_by`. Response complete
  menyertakan `data.stock_deduction = {deducted_pieces,
  already_deducted, movements[]}`.
- **Timing pengurangan stok:** stok fisik per lokasi
  (`quantity_pieces`/`physical_pieces`, agregat `sellable_stock`)
  hanya berkurang setelah checklist lokasi itu lengkap
  terkonfirmasi, tepat sekali (complete ulang/reopen-complete tidak
  mengurangi lagi). Sebelum lengkap, alokasi menjadi reservasi
  (`reserved_pieces`/`reserved_stock`) yang mencegah oversell;
  payload produk membedakan fisik vs `available_pieces` /
  `total_available_pieces`. Finalize/invoice **tidak** mengurangi
  stok. Cancel/revisi sebelum lengkap melepas reservasi tanpa
  mengurangi fisik; sesudah lengkap bagian terkurangi di-restock ke
  lokasi asal. Retur sellable sebelum checklist menjadi *return
  offset* (fisik tidak bertambah, checklist kelak tidak mengurangi
  bagian itu); sesudah checklist di-restock ke lokasi asal.
- **Realtime checklist:** event `warehouse_checklist.changed` pada
  channel privat `store.{storeId}.checklists.updates` dan
  `store.{storeId}.checklists.order.{orderId}` (admin utama store
  yang sama + admin_gudang terikat store yang sama). Payload:
  `{order_id, order_number, action, checklist:{id, location, status,
  total_items, checked_items, completed_by, completed_at,
  stock_deducted, stock_deducted_at, stock_deducted_by}, actor_id,
  server_time}` tanpa `can_mutate` (bergantung penerima).
- **Stok gudang luar admin_gudang = pindahan dari store, bukan stok
  baru:** `POST /api/v1/admin-gudang/products` (tambah item qty N)
  dan `PATCH /api/v1/admin-gudang/products/{id}` edit qty naik
  mengambil selisihnya dari stok **tersedia** store (fisik −
  reservasi − hold; contoh store 300 + tambah 5 → store 295, gudang
  luar +5, total agregat tetap 300). Selisih melebihi tersedia
  ditolak `422 INSUFFICIENT_AVAILABLE_STOCK` dengan detail
  `physical_pieces`/`reserved_pieces`/`held_pieces`/
  `available_pieces`/`requested_pieces`. Edit qty turun dan
  `DELETE` baris stok gudang luar yang masih ber-qty **ditolak
  `422 WAREHOUSE_TRANSFER_APPROVAL_REQUIRED`** (details
  `direction: warehouse_to_store`, `from/to_stock_location_id`,
  `quantity_before/after`, `requested_pieces` = selisih edit turun
  / qty penuh hapus baris, `requires_admin_approval: true`,
  `transfer_request_endpoint`) **tanpa menggerakkan stok**:
  pindah gudang luar -> store oleh admin_gudang hanya lewat
  pengajuan persetujuan admin utama di bawah, endpoint lama ini
  bukan jalan pintasnya. `DELETE` langsung hanya baris kosong
  qty 0. Semua pindahan yang terjadi atomik dan tercatat
  sebagai transfer (`stock_transfers` + pasangan movement
  `transfer_out`/`transfer_in` ber-referensi `stock_transfer`);
  response menyertakan `quantity_before/after` (gudang luar),
  `store_quantity_before/after`, dan `transfer_id` (`null` bila qty
  tidak berubah). Setiap item `GET /api/v1/admin-gudang/products`
  (daftar katalog/picker termasuk barang yang belum ada di gudang
  luar, dan daftar `has_stock=1`), `GET
  /api/v1/admin-gudang/products/{id}`, serta `data.product` response
  POST/PATCH memuat `store_available_pieces` per item: stok
  tersedia store (fisik store − reservasi pesanan confirmed − hold
  draft di store), batas selisih yang boleh dipindahkan (response
  POST/PATCH: nilai sesudah pindahan), tanpa harga/modal dan tanpa
  rincian lokasi lain. Qty gudang luar tetap tidak boleh di bawah
  reservasi + hold lokasi itu (`422
  STOCK_LOCATION_QTY_BELOW_BOOKED`). Stok baru hanya masuk lewat
  penerimaan admin utama (`initial-stock`/`restock`, boleh diarahkan
  ke gudang luar sebagai stok supplier baru berbiaya) atau koreksi
  opname admin utama — bukan lewat admin_gudang.
- **Transfer dua arah store <-> gudang luar (admin utama):**
  `GET /api/v1/admin/inventory/transfers` (filter `product_id`,
  `to_stock_location_id`, `direction`, `date_from`, `date_to`,
  `per_page`),
  `POST /api/v1/admin/inventory/transfers` dengan `product_id`,
  `to_stock_location_id` (id **gudang luar aktif store sendiri yang
  terlibat**; field lama dipertahankan apa adanya),
  `quantity_pieces` (>0), `direction?`
  (`store_to_warehouse` = store -> gudang luar, **default bila
  absen** sehingga request lama tidak berubah;
  `warehouse_to_store` = gudang luar -> store, menarik/menurunkan
  stok kembali ke store), `reason` wajib, `idempotency_key?`
  (8–128 karakter; replay payload sama termasuk direction
  mengembalikan transfer yang sama `idempotent_replay: true`,
  payload beda termasuk arah dibalik `409 IDEMPOTENCY_CONFLICT`).
  Atomik satu transaksi: qty fisik asal berkurang, tujuan
  bertambah, agregat tidak berubah; qty tidak boleh melebihi stok
  **tersedia lokasi asal** (fisik − reservasi pesanan − hold draft
  lokasi itu), gagal `422 INSUFFICIENT_AVAILABLE_STOCK` dengan
  details `direction`, `from/to_stock_location_id`,
  `physical/reserved/held/available/requested_pieces`. Gudang luar
  toko lain/nonaktif `422 STOCK_LOCATION_INVALID`, barang toko lain
  `404`. Respons `data.transfer` memuat `direction` +
  `from/to_stock_location_id`/`from/to_stock_location` sesuai arah
  sebenarnya (arah balik: from = gudang luar, to = store) dan
  `from/to_balance_before/after`. Admin gudang gudang luar yang
  terlibat menerima notifikasi dua arah
  (`stock_transfer.received` / `stock_transfer.pulled_back`).
  Endpoint ini tetap khusus administrator (admin_gudang/sales
  `403` dua arah); admin_gudang hanya tambah/edit naik qty
  gudangnya langsung, sedangkan turun/hapus ber-qty lewat
  pengajuan persetujuan di bawah.
- **Permintaan pindah stok gudang luar -> store (admin_gudang,
  disetujui admin utama):** `POST /api/v1/warehouse-transfer-requests`
  (akses admin_gudang saja) dengan `product_id`, `quantity_pieces`
  (>0), `reason?` (maks 500); gudang asal ditentukan server dari
  ikatan admin_gudang (field lokasi di body diabaikan), tujuan
  lokasi store toko yang sama, **stok belum bergerak** selagi
  `pending`. Qty tidak boleh melebihi stok tersedia gudang asal
  (fisik − reservasi − hold) saat diajukan, gagal `422
  INSUFFICIENT_AVAILABLE_STOCK` (details sama seperti transfer
  langsung, `direction: warehouse_to_store`); belum terikat gudang
  luar aktif `403 ADMIN_GUDANG_LOCATION_REQUIRED`, barang toko lain
  `404`. Respons `201`: `data` adalah permintaan itu sendiri
  `{id, product_id, product_name, product_code,
  from_stock_location_id, from_location_name,
  to_stock_location_id, to_location_name, quantity_pieces, reason,
  status: pending|approved|rejected,
  requested_by{id,name,username},
  reviewed_by: null|{id,name,username}, reviewed_at: null|ISO,
  created_at: ISO}` (salinan yang sama di `data.request`; tambahan
  `from/to_location_label`, `review_reason`, `stock_transfer_id`).
  `GET /api/v1/warehouse-transfer-requests?status?` mengembalikan
  `data` berupa **array** permintaan bentuk yang sama, urut terbaru:
  admin_gudang hanya permintaan gudang luar tugasnya, admin utama
  semua permintaan tokonya. Admin utama menerima notifikasi
  `warehouse_transfer_request.created` saat permintaan baru.
  `POST /api/v1/admin/warehouse-transfer-requests/{id}/approve`
  (admin utama saja): stok tersedia asal dicek ulang lalu stok
  bergerak atomik gudang luar -> store, total tetap, status
  `approved`, `reviewed_by/at` terisi, `stock_transfer_id` menunjuk
  transfernya; stok tidak lagi cukup `422
  INSUFFICIENT_AVAILABLE_STOCK` dan permintaan **tetap pending**.
  `POST /api/v1/admin/warehouse-transfer-requests/{id}/reject`
  (admin utama saja, body `reason?` tersimpan sebagai
  `review_reason`): stok tidak bergerak, status `rejected`.
  Permintaan yang sudah ditinjau tidak bisa ditinjau lagi (double
  approve/reject, approve sesudah reject, dan sebaliknya) `422
  WAREHOUSE_TRANSFER_REQUEST_NOT_PENDING` dengan details `status`;
  permintaan toko lain `404`. Pengaju menerima notifikasi
  `warehouse_transfer_request.approved` /
  `warehouse_transfer_request.rejected`. Riwayat: persetujuan tampil
  sebagai event transfer biasa dengan `warehouse_transfer_request_id`
  + `requested_by`/`reviewed_by` dan `narrative` menyebut pengaju +
  penyetuju; penolakan tampil sebagai event
  `type: warehouse_transfer_rejected` (label `Permintaan transfer
  ditolak`, `quantity_delta: 0`) dengan narasi penolakan + sisa
  kedua lokasi + alasan penolakan.
- **Riwayat pergerakan stok:** admin utama
  `GET /api/v1/admin/inventory/movements`, admin_gudang
  `GET /api/v1/admin-gudang/stock-movements` (dipaksa hanya gudang
  terikatnya, termasuk event yang menyentuh gudang itu sebagai
  asal/tujuan). Filter: `product_id`, `stock_location_id`,
  `movement_type`, `stock_bucket`, `reference_type`, `reference_id`,
  `date_from`, `date_to`, `per_page`. Respons daftar **event**:
  pasangan ledger `transfer_out`/`transfer_in` digabung satu event
  (filter lokasi asal maupun tujuan menampilkan event yang sama
  satu kali; tanpa filter juga satu kali; filter `movement_type`
  `transfer`/`transfer_out`/`transfer_in` ketiganya memilih event
  gabungan itu). Tiap event: `id`, `event_id`
  (`transfer:{transfer_id}` / `movement:{id}`), `movement_ids`,
  `type` + `movement_type` (kode; transfer = `transfer`),
  `legacy_movement_types`, `label` Bahasa Indonesia manusiawi
  (mis. `Transfer stok`, `Penjualan`, `Retur diterima`,
  `Retur layak jual`, `Retur tidak layak jual`,
  `Pemeriksaan retur selesai`, `Penerimaan stok`, `Koreksi stok`,
  `Checklist pesanan` — tidak pernah snake_case mentah),
  `quantity` (positif), `quantity_delta` (bertanda; transfer tanpa
  filter lokasi = 0 karena total tetap, dengan filter lokasi =
  -qty di asal / +qty di tujuan), `quantity_delta_for_location`,
  `direction` (`in`/`out`/`none` relatif lokasi filter; transfer
  tanpa filter = `null`), `transfer_direction`
  (`store_to_warehouse`/`warehouse_to_store` untuk event transfer,
  `null` selainnya), `narrative` (kalimat manusia siap tampil
  untuk event transfer dua arah: "{aktor} memindahkan {qty} pcs
  {barang} ({kode}) dari {asal} ke {tujuan}. Sisa {asal}: {x} pcs;
  sisa {tujuan}: {y} pcs. {tanggal} pukul {jam} WIB." dengan
  tanggal/jam Asia/Jakarta; `null` untuk event lain),
  `product{id,item_code,name}` (snapshot bila barang terhapus) +
  `item_code_snapshot`/`product_name_snapshot`,
  `stock_bucket` + `stock_bucket_label`,
  `location`/`from_location`/`to_location`
  (`{id,type: store|external,name,label}` atau `null` bila tidak
  relevan), field lama `stock_location_id`/`stock_location`,
  `from_stock_location_id`/`from_stock_location`,
  `to_stock_location_id`/`to_stock_location`,
  `location_balance_before/after` (sisi lokasi filter, atau sisi
  asal transfer), `from_balance_before/after`,
  `to_balance_before/after`, `reserved_before/after`,
  `balance_before/after` + `total_before/after` (agregat bucket),
  `reference{type,id,label,number,order_id,order_number}` +
  `reference_type/id` dan id spesifik (`transfer_id`, `order_id`,
  `checklist_id`, `sales_return_id`, `sales_return_inspection_id`,
  `stock_receipt_id`, `stock_operation_id`; `null` bila bukan),
  `pair_group_id`, `actor{id,name,username}`, `notes`,
  `occurred_at` + `created_at` (ISO 8601). Contoh transfer 9 pcs
  Store (69) -> Gudang Luar 1 (0): satu event `quantity: 9`,
  `from_location {type: store, name: Store}`,
  `to_location {type: external, name: Gudang Luar 1}`,
  `from_balance 69->60`, `to_balance 0->9`, `total 69->69`.
- **Nilai Uang:** Selalu disimpan dan dihitung menggunakan **presisi fixed-point / `DECIMAL`** (mis. `DECIMAL(15, 2)` di MySQL atau `brick/math` / integer sen/rupiah konsisten), **bukan floating-point biner (`FLOAT` / `DOUBLE`)** untuk mencegah galat pembulatan.
