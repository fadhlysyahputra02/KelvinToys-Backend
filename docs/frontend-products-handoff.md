# Frontend Products Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini menjadi acuan integrasi modul **Master Barang (Tahap 3A)** berdasarkan implementasi dan pengujian aktual backend.

> **Catatan Pembaruan (Penyatuan Alur Barang & Stok):** Untuk alur form terpadu "Barang & Stok" (identitas + harga + modal opsional + stok awal opsional), gunakan `POST /api/v1/admin/products/unified` sesuai [`docs/frontend-unified-products-handoff.md`](frontend-unified-products-handoff.md). Endpoint `PATCH /api/v1/admin/products/{id}` secara eksplisit menolak field `sellable_stock`, `stock`, `latest_cost_piece`, dan `has_stock_history` (`422 VALIDATION_ERROR`).

## 1. Daftar Endpoint

| Method | Endpoint | Akses | Keterangan |
| --- | --- | --- | --- |
| `GET` | `/api/v1/products` | `administrator`, `sales` | Daftar barang paginated (`sales` hanya melihat aktif) |
| `GET` | `/api/v1/products/{id}` | `administrator`, `sales` | Detail barang (`sales` mendapat `404` jika nonaktif) |
| `GET` | `/api/v1/admin/products/similar-candidates` | `administrator` | Cek kandidat nama mirip sebelum simpan |
| `POST` | `/api/v1/admin/products` | `administrator` | Tambah barang baru |
| `PATCH` | `/api/v1/admin/products/{id}` | `administrator` | Ubah data barang (wajib kirim `version`) |
| `PATCH` | `/api/v1/admin/products/{id}/status` | `administrator` | Aktifkan/nonaktifkan barang (wajib kirim `version`) |

## 2. Field, Tipe Data, & Validasi

| Field | Tipe JSON | Aturan Validasi Backend |
| --- | --- | --- |
| `id` | `int` | ID internal (read-only) |
| `item_code` | `string` | Wajib, unik (case-insensitive; server trim + uppercase), maks 64 karakter |
| `name` | `string` | Wajib, maks 255 karakter |
| `pieces_per_box` | `int` | Wajib integer positif (`>= 1`, maks `1000000`) |
| `selling_price_piece` | `string` (decimal) | Wajib non-negatif (`>= 0`), format desimal maks 2 angka di belakang koma (contoh `"45000.50"`) |
| `selling_price_box` | `string` (decimal) | Wajib non-negatif (`>= 0`), format desimal maks 2 angka di belakang koma (contoh `"510000.00"`) |
| `is_active` | `bool` | Status aktif barang |
| `version` | `int` | Versi concurrency; wajib dikirim saat `PATCH` |
| `created_at`, `updated_at` | `string` (ISO-8601) | Timestamp server |

> **Penting (Decimal String):** `selling_price_piece` dan `selling_price_box` dikirim dan direkomendasikan dikirim balik sebagai **decimal string** (mis. `"45000.50"`), bukan `double`/`float` biner, untuk menjaga presisi rupiah/desimal.

## 3. Pagination, Pencarian, & Sorting (`GET /api/v1/products`)

- **Default `per_page`:** `25` (rentang valid `1`–`100`).
- **Pencarian (`search`):** Mencari berdasarkan `item_code` atau `name`. Urutan prioritas otomatis:
  1. Kecocokan `item_code` exact
  2. Kecocokan prefix `item_code`
  3. Kecocokan `item_code` substring / `name`
- **Filter (`is_active`):** Hanya berlaku untuk `administrator`. Untuk `sales`, server selalu memaksa `is_active = true`.
- **Sorting (`sort_by`, `sort_dir`):** Whitelist `sort_by`: `item_code`, `name`, `selling_price_piece`, `selling_price_box`, `created_at`, `updated_at`.

## 4. Alur Nama Mirip & Konfirmasi (`acknowledge_similar_name`)

1. Saat `POST /api/v1/admin/products` atau `PATCH /api/v1/admin/products/{id}` (jika `name` berubah), backend mencari kandidat nama yang mirip.
2. Jika kandidat ditemukan dan `acknowledge_similar_name` bernilai `false` / tidak dikirim, server mengembalikan `422`:
   ```json
   {
     "success": false,
     "error": {
       "code": "SIMILAR_NAME_CONFIRMATION_REQUIRED",
       "message": "Ditemukan barang dengan nama yang sama atau mirip. Konfirmasi untuk melanjutkan penyimpanan.",
       "details": {
         "candidates": [
           {
             "id": 1,
             "item_code": "KT-SIM-01",
             "name": "Puzzle Kayu Hewan",
             "is_active": true
           }
         ]
       }
     }
   }
   ```
3. Tampilkan dialog konfirmasi daftar kandidat kepada admin. Jika admin setuju tetap menyimpan, kirim ulang request yang sama dengan `"acknowledge_similar_name": true`.
4. **Catatan:** `acknowledge_similar_name: true` **tidak** melewati validasi `item_code` duplikat; kode duplikat tetap ditolak `422 VALIDATION_ERROR`.

## 5. Optimistic Concurrency (`version` & `409 VERSION_CONFLICT`)

- Setiap `PATCH /api/v1/admin/products/{id}` dan `PATCH /api/v1/admin/products/{id}/status` **wajib** menyertakan `version` terakhir yang dimiliki form.
- Jika admin lain sudah mengubah barang terlebih dahulu, server menolak update dengan `409 Conflict`:
  ```json
  {
    "success": false,
    "error": {
      "code": "VERSION_CONFLICT",
      "message": "Data barang telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.",
      "details": {
        "current_version": 2,
        "current_product": {
          "id": 1,
          "item_code": "KT-001",
          "name": "Mobil Remote Control Turbo",
          "pieces_per_box": 12,
          "selling_price_piece": "47500.25",
          "selling_price_box": "510000.00",
          "is_active": true,
          "version": 2
        }
      }
    }
  }
  ```
- Di UI Flutter, tangkap `VERSION_CONFLICT`, tampilkan pesan bahwa data sudah berubah, dan perbarui state form dari `error.details.current_product` (atau muat ulang detail).
