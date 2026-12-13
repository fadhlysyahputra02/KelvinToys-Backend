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

Untuk `VALIDATION_ERROR`, objek `error` juga menyertakan `details` berisi daftar error per field.

### Daftar Kode Error

| HTTP Status | `error.code` | Kapan Terjadi |
| --- | --- | --- |
| `422` | `VALIDATION_ERROR` | Payload request tidak valid (mis. field wajib kosong, `username` sudah dipakai). |
| `401` | `INVALID_CREDENTIALS` | `username` tidak ditemukan, password salah, atau akun nonaktif saat login (sengaja disamakan agar tidak membocorkan status akun). |
| `401` | `UNAUTHENTICATED` | Tidak ada sesi/token valid, atau token mobile sudah dicabut/kedaluwarsa. |
| `401` | `SESSION_REPLACED` | Sesi Web atau token mobile digantikan oleh login baru (`sales`), reset password, atau penonaktifan akun. |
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

### `GET /sanctum/csrf-cookie`
Menginisialisasi cookie sesi dan `XSRF-TOKEN` untuk klien Web sebelum melakukan `POST /api/v1/auth/web/login` atau `POST /api/v1/auth/logout`.
- **Auth:** Publik (Web).
- **Respons:** `204 No Content` dengan header `Set-Cookie`.

### `POST /api/v1/auth/web/login`
Login Web stateful menggunakan session cookie (`HttpOnly`). **Tidak** mengembalikan bearer token.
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
Login Android menggunakan bearer token Sanctum.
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
Mengakhiri sesi/token saat ini saja (pada `administrator`, sesi lain tetap aktif; pada `sales`, sesi lama yang sudah digantikan mendapat `401 SESSION_REPLACED` dan tidak mencabut sesi terbaru).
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
