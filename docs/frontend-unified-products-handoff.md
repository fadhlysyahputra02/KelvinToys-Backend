# Frontend Unified Products & Inventory Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini adalah panduan mandiri (*self-contained*) untuk menu terpadu **"Barang & Stok"** di Flutter Web dan Flutter Android berdasarkan implementasi aktual backend.

> **Keputusan Endpoint:** Backend mempertahankan `POST /api/v1/admin/products` untuk kompatibilitas backward, dan menyediakan endpoint orkestrasi baru **`POST /api/v1/admin/products/unified`** untuk pembuatan barang baru terpadu (identitas + harga jual + modal opsional + stok awal opsional) secara atomik dalam satu transaksi database dengan idempotency.

---

## 1. Create Barang Terpadu (`POST /api/v1/admin/products/unified`)

- **Akses:** `administrator` saja (`sales` ditolak `403 FORBIDDEN`).
- **Idempotency Scope:** Unik per `(actor_id, operation, idempotency_key)` pada tabel `idempotency_keys`. Replay dicek **sebelum** validasi keunikan `item_code`, sehingga retry request sukses tidak tertolak oleh `item_code` yang baru dibuat.

### 1.1 Spesifikasi Field Request
| Field | Tipe | Required | Default | Batasan |
| --- | --- | --- | --- | --- |
| `idempotency_key` | `string` | Wajib | - | Min `8`, maks `128` karakter |
| `item_code` | `string` | Wajib | - | Maks `64` karakter; di-trim & uppercase, unik (case-insensitive) |
| `name` | `string` | Wajib | - | Maks `255` karakter |
| `pieces_per_box` | `int` | Wajib | - | Integer `1`..`1000000` |
| `selling_price_piece` | `string` (decimal) | Wajib | - | Non-negatif, maks 2 desimal (`0`..`999999999999.99`) |
| `selling_price_box` | `string` (decimal) | Wajib | - | Non-negatif, maks 2 desimal (`0`..`999999999999.99`) |
| `is_active` | `bool` | Opsional | `true` | Status aktif barang |
| `latest_cost_piece` | `string\|null` | Opsional (**Wajib jika `initial_stock` diisi**) | `null` | Modal acuan per PCS, non-negatif, maks 2 desimal |
| `initial_stock` | `object\|null` | Opsional | `null` | Jika diisi, membuat `initial_stock` receipt & movement secara atomik |
| `initial_stock.input_quantity` | `int` | Wajib jika `initial_stock != null` | - | Integer `1`..`1000000` (dalam `input_unit`) |
| `initial_stock.input_unit` | `string` | Wajib jika `initial_stock != null` | - | Enum: `"pcs"` \| `"box"` |
| `initial_stock.notes` | `string\|null` | Opsional | `null` | Maks `500` karakter |
| `acknowledge_similar_name` | `bool` | Opsional | `false` | Konfirmasi nama mirip |
| `acknowledge_zero_cost` | `bool` | Opsional | `false` | Konfirmasi modal `"0.00"` |
| `acknowledge_below_cost` | `bool` | Opsional | `false` | Konfirmasi harga jual di bawah modal |

### 1.2 Payload Lengkap Tiga Kasus (A / B / C)

**Kasus A — Tanpa Modal & Tanpa Stok Awal:**
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440001",
  "item_code": "KT-UNI-A",
  "name": "Balon Warna",
  "pieces_per_box": 100,
  "selling_price_piece": "1000.00",
  "selling_price_box": "90000.00",
  "is_active": true
}
```
*(Hasil: `sellable_stock = 0`, `latest_cost_piece = null`, `has_stock_history = false`, `receipt = null`.)*

**Kasus B — Dengan Modal, Tanpa Stok Awal:**
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440002",
  "item_code": "KT-UNI-B",
  "name": "Gasing Kayu",
  "pieces_per_box": 20,
  "selling_price_piece": "12000.00",
  "selling_price_box": "220000.00",
  "latest_cost_piece": "8000.00"
}
```
*(Hasil: `sellable_stock = 0`, `latest_cost_piece = "8000.00"`, `has_stock_history = false`, `receipt = null`. Barang tetap memenuhi syarat untuk input stok awal di kemudian hari.)*

**Kasus C — Dengan Modal & Stok Awal (`pcs` atau `box`):**
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440003",
  "item_code": "KT-UNI-CBOX",
  "name": "Mobil Miniatur",
  "pieces_per_box": 12,
  "selling_price_piece": "25000.00",
  "selling_price_box": "280000.00",
  "latest_cost_piece": "18000.00",
  "initial_stock": {
    "input_quantity": 2,
    "input_unit": "box",
    "notes": "Stok awal dus"
  }
}
```
*(Hasil: `sellable_stock = 24`, `latest_cost_piece = "18000.00"`, `has_stock_history = true`, `receipt` berisi detail `initial_stock` dengan `total_pieces = 24` dan `line_total_cost = "432000.00"`.)*

### 1.3 Respons Sukses Pertama (`201 Created`) & Replay (`200 OK`)
```json
{
  "success": true,
  "data": {
    "product": {
      "id": 10,
      "item_code": "KT-UNI-CBOX",
      "name": "Mobil Miniatur",
      "pieces_per_box": 12,
      "selling_price_piece": "25000.00",
      "selling_price_box": "280000.00",
      "sellable_stock": 24,
      "latest_cost_piece": "18000.00",
      "has_stock_history": true,
      "is_active": true,
      "version": 1,
      "created_at": "2026-12-14T11:35:00+00:00",
      "updated_at": "2026-12-14T11:35:00+00:00"
    },
    "receipt": {
      "id": 15,
      "receipt_number": "RCV-20261214113500-AB12CD",
      "type": "initial_stock",
      "notes": "Stok awal dus",
      "created_by": {
        "id": 1,
        "name": "Admin Utama",
        "username": "admin_kelvin"
      },
      "posted_at": "2026-12-14T11:35:00+00:00",
      "created_at": "2026-12-14T11:35:00+00:00",
      "items": [
        {
          "id": 22,
          "product_id": 10,
          "product": {
            "id": 10,
            "item_code": "KT-UNI-CBOX",
            "name": "Mobil Miniatur"
          },
          "input_quantity": 2,
          "input_unit": "box",
          "snapshot_pieces_per_box": 12,
          "total_pieces": 24,
          "unit_cost_piece": "18000.00",
          "line_total_cost": "432000.00",
          "set_as_latest_cost": true
        }
      ]
    },
    "idempotent_replay": false
  }
}
```
- Pada replay dengan `idempotency_key` dan data bisnis sama: HTTP **`200 OK`** dan `data.idempotent_replay = true` (`receipt` bernilai `null` pada Kasus A/B).
- Pada `idempotency_key` sama dengan data bisnis berbeda: **`409 IDEMPOTENCY_CONFLICT`**.

---

## 2. Urutan Warning & Acknowledgement
Jika beberapa warning berlaku sekaligus sebelum penyimpanan, backend memeriksa secara berurutan tanpa menulis data parsial:
1. **`422 SIMILAR_NAME_CONFIRMATION_REQUIRED`** (`acknowledge_similar_name: true`)
2. **`422 ZERO_COST_CONFIRMATION_REQUIRED`** (`acknowledge_zero_cost: true`)
3. **`422 BELOW_COST_CONFIRMATION_REQUIRED`** (`acknowledge_below_cost: true`)

Setelah user mengonfirmasi, frontend dapat mengirim ulang request dengan **`idempotency_key` yang sama** disertai flag `acknowledge_*` terkait (karena warning tidak mengonsumsi `idempotency_key`).

---

## 3. Halaman Terpadu Barang & Stok (List, Detail, & Tindakan Terpisah)

### 3.1 List & Detail untuk Halaman Terpadu (`GET /api/v1/inventory/products` & `GET /api/v1/inventory/products/{id}`)
Satu query efisien (tanpa N+1):
- **Sales:** menerima `id`, `item_code`, `name`, `pieces_per_box`, `selling_price_piece`, `selling_price_box`, `sellable_stock`, `is_active` (hanya produk aktif; **tanpa** `latest_cost_piece`, `has_stock_history`, atau `version`).
- **Administrator:** menerima seluruh field di atas ditambah `latest_cost_piece` (`string|null`), `has_stock_history` (`bool`), `version` (`int`), `created_at`, `updated_at`.

### 3.2 Tindakan Terpisah untuk Barang Existing
1. **Edit Identitas / Harga:** `PATCH /api/v1/admin/products/{id}` (wajib kirim `version`). **Ditolak (`422 VALIDATION_ERROR`)** jika mengirim `sellable_stock`, `stock`, `latest_cost_piece`, atau `has_stock_history`.
2. **Aktif / Nonaktif Barang:** `PATCH /api/v1/admin/products/{id}/status` (wajib kirim `version` & `is_active`).
3. **Stok Awal (jika `has_stock_history == false`):** `POST /api/v1/admin/inventory/initial-stock` (wajib `idempotency_key`).
4. **Restock:** `POST /api/v1/admin/inventory/restock` (wajib `idempotency_key`, opsional `expected_pieces_per_box`).
5. **Ubah Modal Manual:** `PATCH /api/v1/admin/products/{id}/cost` (wajib `version`, `latest_cost_piece`, `reason`).
6. **Histori:** `GET /api/v1/admin/inventory/receipts`, `GET /api/v1/admin/inventory/receipts/{id}`, `GET /api/v1/admin/inventory/movements`, dan `GET /api/v1/admin/products/{id}/cost-history`.

### 3.3 Makna `version` dan `has_stock_history`
- `version`: naik `+1` setiap edit identitas/harga, toggle status, atau ubah modal manual (`409 VERSION_CONFLICT` jika basi).
- `has_stock_history`: `true` hanya jika produk pernah memiliki pergerakan stok (`initial_stock` atau `restock`). Menetapkan modal awal (Kasus B) atau mengubah modal/nama **tidak** mengubah `has_stock_history` menjadi `true`.
