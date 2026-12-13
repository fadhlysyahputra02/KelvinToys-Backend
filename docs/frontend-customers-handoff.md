# Frontend Customers Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini menjadi acuan integrasi modul **Master Customer Langganan (Tahap 3B)** berdasarkan implementasi dan pengujian aktual backend.

> **Belum Tersedia pada Tahap 3B:** Endpoint pesanan, histori pembelian customer, dan retensi transaksi belum dibuat. Sales tidak memperoleh histori transaksi customer dari endpoint master customer.

## 1. Daftar Endpoint

| Method | Endpoint | Akses | Keterangan |
| --- | --- | --- | --- |
| `GET` | `/api/v1/customers` | `administrator`, `sales` | Daftar customer paginated (`sales` hanya melihat aktif) |
| `GET` | `/api/v1/customers/{id}` | `administrator`, `sales` | Detail customer (`sales` mendapat `404` jika nonaktif) |
| `GET` | `/api/v1/admin/customers/similar-candidates` | `administrator` | Cek kandidat nama mirip sebelum simpan |
| `POST` | `/api/v1/admin/customers` | `administrator` | Tambah customer langganan baru |
| `PATCH` | `/api/v1/admin/customers/{id}` | `administrator` | Ubah nama customer (wajib kirim `version`) |
| `PATCH` | `/api/v1/admin/customers/{id}/status` | `administrator` | Aktifkan/nonaktifkan customer (wajib kirim `version`) |

## 2. Field, Tipe Data, & Validasi

| Field | Tipe JSON | Aturan Validasi Backend |
| --- | --- | --- |
| `id` | `int` | ID unik customer langganan (dipakai nanti sebagai `customer_id` pada pesanan) |
| `name` | `string` | Wajib, maks 255 karakter; server melakukan trim dan normalisasi spasi berulang (tidak harus unik) |
| `is_active` | `bool` | Status aktif customer |
| `version` | `int` | Versi concurrency; wajib dikirim saat `PATCH` |
| `created_at`, `updated_at` | `string` (ISO-8601) | Timestamp server |

## 3. Pagination, Pencarian, & Sorting (`GET /api/v1/customers`)

- **Default `per_page`:** `25` (rentang valid `1`–`100`).
- **Pencarian (`search`):** Mencari berdasarkan `name`.
- **Filter (`is_active`):** Hanya berlaku untuk `administrator`. Untuk `sales`, server selalu memaksa `is_active = true`.
- **Sorting (`sort_by`, `sort_dir`):** Whitelist `sort_by`: `id`, `name`, `created_at`, `updated_at` (deterministik dengan tie-breaker `id ASC`).

## 4. Alur Nama Sama/Mirip & Konfirmasi (`acknowledge_similar_name`)

1. Karena dua customer berbeda boleh memiliki nama yang sama, nama yang sama/mirip memunculkan kandidat untuk diperiksa administrator.
2. Jika kandidat ditemukan saat `POST` atau `PATCH` (ketika nama berubah) dan `acknowledge_similar_name` tidak bernilai `true`, server mengembalikan `422`:
   ```json
   {
     "success": false,
     "error": {
       "code": "SIMILAR_NAME_CONFIRMATION_REQUIRED",
       "message": "Ditemukan customer dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.",
       "details": {
         "candidates": [
           {
             "id": 1,
             "name": "Bintang Mainan",
             "is_active": true
           }
         ]
       }
     }
   }
   ```
3. Tampilkan dialog daftar kandidat (beserta `id` dan status aktif `is_active`) kepada admin. Jika admin tetap ingin membuat/mengubah record terpisah, kirim ulang dengan `"acknowledge_similar_name": true`.

## 5. Optimistic Concurrency (`version` & `409 VERSION_CONFLICT`)

- Setiap `PATCH /api/v1/admin/customers/{id}` dan `PATCH /api/v1/admin/customers/{id}/status` **wajib** menyertakan `version` terbaru.
- Jika terjadi bentrokan edit admin lain, server mengembalikan `409 Conflict` dengan `error.code = "VERSION_CONFLICT"`, `error.details.current_version`, dan `error.details.current_customer`.
