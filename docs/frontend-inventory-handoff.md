# Frontend Inventory & Cost Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini adalah kontrak mandiri (*self-contained*) untuk integrasi modul **Tahap 4A: Stok Awal, Restock Barang Layak Jual, Modal Terbaru (Latest Cost Reference), dan Riwayat Stok** berdasarkan implementasi aktual backend Laravel.

> **Belum Tersedia pada Tahap 4A:** Modul **booking/pesanan**, **barang rusak/penyesuaian stok**, **retur**, **laporan laba**, **supplier/PO/hutang**, serta **endpoint lookup/reconciliation idempotency key** belum dibuat pada tahap ini.

---

## 1. Aturan Umum, Satuan, & Format Nilai

- **Satuan Input vs Saldo:**
  - `input_quantity`: jumlah dalam satuan yang dipilih pada `input_unit` (`"pcs"` atau `"box"`), selalu integer positif (`>= 1`).
  - `total_pieces` dan `sellable_stock`: **selalu dalam satuan `pcs`** (integer). Contoh: `input_quantity = 2` dengan `input_unit = "box"` dan `snapshot_pieces_per_box = 12` menghasilkan `total_pieces = 24`.
- **Nilai Uang (Decimal String):**
  - `latest_cost_piece`, `unit_cost_piece`, `line_total_cost`, `cost_before`, `cost_after`, `selling_price_piece`, `selling_price_box`, dan `expected_box_cost` selalu dikirim sebagai **decimal string** dengan 2 angka di belakang koma (contoh `"10200.00"`), bukan float biner.
  - Pada input request, backend menerima numeric/string non-negatif maksimal 2 desimal (`regex: /^\d+(\.\d{1,2})?$/`), dan **sangat disarankan mengirimnya sebagai decimal string**.
- **Modal `null` vs `"0.00"`:**
  - `latest_cost_piece: null` berarti modal acuan produk **belum pernah ditetapkan**.
  - Modal `"0.00"` berarti modal nol secara eksplisit dan memerlukan konfirmasi (`acknowledge_zero_cost: true`).
- **Pembulatan:** `line_total_cost = unit_cost_piece * total_pieces` dihitung dengan `BigDecimal` dan dibulatkan `HALF_UP` ke 2 angka di belakang koma.
- **Immutability:** Dokumen penerimaan (`stock_receipts`) yang sudah diposting **tidak dapat diubah atau dihapus** (`PATCH`/`PUT`/`DELETE` mengembalikan `405`).

---

## 2. Request Stok Awal & Restock

### 2.1 `POST /api/v1/admin/inventory/initial-stock`
- **Akses:** `administrator` saja (`sales` ditolak `403 FORBIDDEN`).
- **Single / Multi-Item:** Mendukung 1 produk maupun multi-item (`items`: minimal `1`, maksimal `100` item per dokumen).
- **Duplikasi Produk dalam Satu Dokumen:** **Tidak boleh** — `product_id` yang sama tidak boleh muncul lebih dari satu kali dalam satu dokumen (`422 INITIAL_STOCK_NOT_ALLOWED`).
- **Aturan Bisnis:** Hanya untuk produk yang belum memiliki histori persediaan (`has_stock_history = false`). Jika sudah pernah ada stok awal atau restock, ditolak dengan `422 INITIAL_STOCK_NOT_ALLOWED`.

### 2.2 `POST /api/v1/admin/inventory/restock`
- **Akses:** `administrator` saja (`sales` ditolak `403 FORBIDDEN`).
- **Single / Multi-Item:** Mendukung 1 produk maupun multi-item (`items`: minimal `1`, maksimal `100` item per dokumen).
- **Duplikasi Produk dalam Satu Dokumen:** Diizinkan (setiap baris diproses berurutan dalam satu transaksi; jika `set_as_latest_cost: true` pada beberapa baris produk sama, baris terakhir yang menjadi modal terbaru).

### 2.3 Spesifikasi Field Request (`initial-stock` & `restock`)

#### Level Dokumen
| Field | Tipe | Required | Default | Batasan / Keterangan |
| --- | --- | --- | --- | --- |
| `idempotency_key` | `string` | Wajib | - | Min `8`, maks `128` karakter (di-trim). |
| `notes` | `string\|null` | Opsional | `null` | Maks `500` karakter. *(Tidak ada input custom nomor referensi atau tanggal transaksi; `receipt_number` dan `posted_at` dibuat oleh server.)* |
| `acknowledge_zero_cost` | `bool` | Opsional | `false` | **Level dokumen**; berlaku untuk seluruh baris berbiaya `0.00` pada dokumen ini. |
| `acknowledge_below_cost` | `bool` | Opsional | `false` | **Level dokumen**; berlaku untuk seluruh peringatan harga jual di bawah modal pada dokumen ini. |
| `items` | `array` | Wajib | - | Min `1`, maks `100` item. |

#### Level Item (`items[*]`)
| Field | Tipe | Required | Default | Batasan / Keterangan |
| --- | --- | --- | --- | --- |
| `product_id` | `int` | Wajib | - | Integer `>= 1`, harus ada di tabel `products`. |
| `input_quantity` | `int` | Wajib | - | Integer `1`..`1000000` (dalam satuan `input_unit`). |
| `input_unit` | `string` | Wajib | - | Enum aktual: `"pcs"` atau `"box"`. |
| `expected_pieces_per_box` | `int\|null` | Opsional | `null` | Integer `1`..`1000000`. Hanya diperiksa jika `input_unit = "box"`. Jika dikirim dan berbeda dari `products.pieces_per_box`, server menolak `409 PIECES_PER_BOX_CONFLICT`. |
| `unit_cost_piece` | `string` (decimal) | Wajib | - | Harga modal **per PCS** (bukan per dus), non-negatif `0`..`999999999999.99`, maks 2 desimal. |
| `set_as_latest_cost` | `bool` | Opsional | `false` | Pilihan eksplisit *"Jadikan modal ini sebagai modal terbaru"*. **Jika `latest_cost_piece` produk masih `null`, penerimaan pertama otomatis menetapkannya sebagai modal terbaru** (mengabaikan `false`). |

#### Contoh Request JSON Valid (`POST /api/v1/admin/inventory/restock`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440000",
  "notes": "Restock mingguan mainan edukasi",
  "acknowledge_zero_cost": false,
  "acknowledge_below_cost": false,
  "items": [
    {
      "product_id": 10,
      "input_quantity": 2,
      "input_unit": "box",
      "expected_pieces_per_box": 12,
      "unit_cost_piece": "10500.00",
      "set_as_latest_cost": true
    }
  ]
}
```

#### Contoh Respons Sukses Pertama (`201 Created`)
```json
{
  "success": true,
  "data": {
    "receipt": {
      "id": 15,
      "receipt_number": "RCV-20261214093000-AB12CD",
      "type": "restock",
      "notes": "Restock mingguan mainan edukasi",
      "created_by": {
        "id": 1,
        "name": "Admin Utama",
        "username": "admin_kelvin"
      },
      "posted_at": "2026-12-14T09:30:00+00:00",
      "created_at": "2026-12-14T09:30:00+00:00",
      "items": [
        {
          "id": 22,
          "product_id": 10,
          "product": {
            "id": 10,
            "item_code": "KT-EDU-01",
            "name": "Puzzle Kayu Angka"
          },
          "input_quantity": 2,
          "input_unit": "box",
          "snapshot_pieces_per_box": 12,
          "total_pieces": 24,
          "unit_cost_piece": "10500.00",
          "line_total_cost": "252000.00",
          "set_as_latest_cost": true
        }
      ]
    },
    "idempotent_replay": false
  }
}
```

#### Contoh Respons Idempotent Replay (`200 OK`)
Jika request dengan `idempotency_key` dan data bisnis yang sama dikirim ulang setelah sukses:
- HTTP Status: **`200 OK`** (bukan `201`).
- Posisi flag: `data.idempotent_replay` bernilai **`true`**.
- `data.receipt` mengembalikan dokumen yang sudah tersimpan tanpa menambah stok lagi.

---

## 3. Aturan Idempotency & Warning

- **Kapan Key Dianggap Terpakai:** `idempotency_key` hanya disimpan ke tabel `stock_receipts` ketika transaksi berhasil diposting (`201 Created`).
- **Jika Terjadi Warning atau Validation Failure:** Respons error (`422 ZERO_COST_CONFIRMATION_REQUIRED`, `422 BELOW_COST_CONFIRMATION_REQUIRED`, `422 VALIDATION_ERROR`, `409 PIECES_PER_BOX_CONFLICT`, dll.) **tidak** membuat `stock_receipt`, **tidak** membuat `stock_movement`, dan **tidak** mengubah stok maupun modal.
- **Resubmit Setelah Warning dengan Key Sama:** Karena key belum tersimpan saat warning, frontend **boleh dan dianjurkan mengirim ulang dengan `idempotency_key` yang sama** disertai `"acknowledge_zero_cost": true` atau `"acknowledge_below_cost": true`.
- **Perbedaan Acknowledgement vs Data Bisnis:** `payload_hash` (SHA-256) dihitung dari `type`, `notes`, dan `items` (**tidak** memasukkan `acknowledge_zero_cost` / `acknowledge_below_cost`).
  - Mengulang request sukses dengan data bisnis sama -> `200 OK`, `data.idempotent_replay = true`, stok tidak bertambah dua kali.
  - Mengirim `idempotency_key` yang sudah berhasil dipakai dengan `items`, `type`, atau `notes` berbeda -> `409 IDEMPOTENCY_CONFLICT`.
- **Scope & Masa Simpan Key:** `idempotency_key` bersifat **unik secara global** pada tabel `stock_receipts` (lintas endpoint `initial-stock` dan `restock`, serta lintas admin) dan tersimpan permanen bersama dokumen penerimaan (belum ada TTL/kedaluwarsa otomatis maupun endpoint lookup/reconciliation).

---

## 4. Perubahan Modal Manual (`PATCH /api/v1/admin/products/{id}/cost`)

- **Akses:** `administrator` saja. Tidak mengubah `sellable_stock`, `selling_price_piece`, maupun `selling_price_box`.

### Request Body
| Field | Tipe | Required | Batasan |
| --- | --- | --- | --- |
| `version` | `int` | Wajib | Integer `>= 1` (*optimistic concurrency*). |
| `latest_cost_piece` | `string` (decimal) | Wajib | Non-negatif `0`..`999999999999.99`, maks 2 desimal. |
| `reason` | `string` | Wajib | Min `3`, maks `500` karakter. |
| `acknowledge_zero_cost` | `bool` | Opsional | Wajib `true` jika `latest_cost_piece = "0.00"`. |
| `acknowledge_below_cost` | `bool` | Opsional | Wajib `true` jika harga jual `pcs` atau `box` di bawah modal baru. |

```json
{
  "version": 1,
  "latest_cost_piece": "14000.00",
  "reason": "Kenaikan harga supplier Q4",
  "acknowledge_zero_cost": false,
  "acknowledge_below_cost": false
}
```

### Respons Sukses (`200 OK`)
```json
{
  "success": true,
  "data": {
    "product": {
      "id": 10,
      "item_code": "KT-EDU-01",
      "name": "Puzzle Kayu Angka",
      "pieces_per_box": 12,
      "selling_price_piece": "15000.00",
      "selling_price_box": "170000.00",
      "sellable_stock": 24,
      "latest_cost_piece": "14000.00",
      "has_stock_history": true,
      "is_active": true,
      "version": 2,
      "created_at": "2026-12-14T08:00:00+00:00",
      "updated_at": "2026-12-14T09:35:00+00:00"
    }
  }
}
```

---

## 5. Daftar & Detail Endpoint Persediaan

### 5.1 `GET /api/v1/inventory/products` & `GET /api/v1/inventory/products/{id}`
- **Query Params (`index`):**
  - `per_page`: integer `1`..`100`, default `25`.
  - `page`: integer `>= 1`, default `1`.
  - `search`: string maks `100` (mencari `item_code` atau `name`, prioritas: exact `item_code` -> prefix `item_code` -> nama).
  - `is_active`: boolean (hanya berlaku untuk `administrator`; untuk `sales`, server selalu memaksa `is_active = true` dan `show` mengembalikan `404` jika produk nonaktif).
  - `sort_by`: whitelist `item_code`, `name`, `sellable_stock`, `selling_price_piece`, `selling_price_box`, `updated_at` (default `name`).
  - `sort_dir`: `asc` | `desc` (default `asc`, tie-breaker `id asc`).

#### Respons `sales` (`GET /api/v1/inventory/products` — tanpa field modal/cost)
```json
{
  "success": true,
  "data": {
    "items": [
      {
        "id": 10,
        "item_code": "KT-EDU-01",
        "name": "Puzzle Kayu Angka",
        "pieces_per_box": 12,
        "selling_price_piece": "15000.00",
        "selling_price_box": "170000.00",
        "sellable_stock": 24,
        "is_active": true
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

#### Respons `administrator` (`GET /api/v1/inventory/products/{id}` — dengan `latest_cost_piece` nullable)
```json
{
  "success": true,
  "data": {
    "product": {
      "id": 10,
      "item_code": "KT-EDU-01",
      "name": "Puzzle Kayu Angka",
      "pieces_per_box": 12,
      "selling_price_piece": "15000.00",
      "selling_price_box": "170000.00",
      "sellable_stock": 24,
      "latest_cost_piece": null,
      "has_stock_history": false,
      "is_active": true,
      "version": 1,
      "created_at": "2026-12-14T08:00:00+00:00",
      "updated_at": "2026-12-14T08:00:00+00:00"
    }
  }
}
```

### 5.2 `GET /api/v1/admin/inventory/receipts` & `GET /api/v1/admin/inventory/receipts/{id}`
- **Query Params (`receipts`):**
  - `per_page`: `1`..`100` (default `25`).
  - `type`: enum `"initial_stock"` | `"restock"`.
  - `product_id`: integer `>= 1`.
  - `date_from`, `date_to`: tanggal format `YYYY-MM-DD` (atau format tanggal valid Laravel `date`), difilter terhadap `posted_at` menggunakan timezone server/aplikasi (`UTC` default kecuali `APP_TIMEZONE` diubah).
- **Sorting:** Tetap `posted_at DESC, id DESC`.
- **Respons `receipts`:** `data.items` (array `StockReceipt` tanpa `items` detail; field `notes` dapat `null`) + `data.pagination`.
- **Respons `receipts/{id}`:** `data.receipt` lengkap dengan `items` (bentuk sama seperti respons `POST /restock`, tanpa `idempotent_replay`).

### 5.3 `GET /api/v1/admin/inventory/movements`
- **Query Params:**
  - `per_page`: `1`..`100` (default `25`).
  - `product_id`: integer `>= 1`.
  - `movement_type`: enum `"initial_stock"` | `"restock"`.
  - `date_from`, `date_to`: tanggal `YYYY-MM-DD` terhadap `created_at` (timezone server).
- **Sorting:** Tetap `id DESC`.
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "items": [
        {
          "id": 1,
          "product_id": 10,
          "product": {
            "id": 10,
            "item_code": "KT-EDU-01",
            "name": "Puzzle Kayu Angka"
          },
          "movement_type": "restock",
          "quantity_delta": 24,
          "balance_before": 0,
          "balance_after": 24,
          "reference_type": "stock_receipt",
          "reference_id": 15,
          "actor": {
            "id": 1,
            "name": "Admin Utama",
            "username": "admin_kelvin"
          },
          "notes": "Restock mingguan mainan edukasi",
          "created_at": "2026-12-14T09:30:00+00:00"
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
  *(Catatan nullable: `product` dapat `null` jika relasi tidak termuat; `notes` bertipe `string|null`.)*

### 5.4 `GET /api/v1/admin/products/{id}/cost-history`
- **Query Params:** `per_page` (`1`..`100`, default `25`). Sorting tetap `id DESC`.
- **Enum `change_source`:** `"initial_stock"` | `"restock"` | `"manual_adjustment"`.
- **Respons (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "product": {
        "id": 10,
        "item_code": "KT-EDU-01",
        "name": "Puzzle Kayu Angka",
        "latest_cost_piece": "14000.00"
      },
      "items": [
        {
          "id": 2,
          "product_id": 10,
          "cost_before": "10500.00",
          "cost_after": "14000.00",
          "change_source": "manual_adjustment",
          "reference_type": null,
          "reference_id": null,
          "reason": "Kenaikan harga supplier Q4",
          "actor": {
            "id": 1,
            "name": "Admin Utama",
            "username": "admin_kelvin"
          },
          "created_at": "2026-12-14T09:35:00+00:00"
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
  *(Catatan nullable: `cost_before` bernilai `null` pada penetapan modal pertama; `reference_type` dan `reference_id` bernilai `null` untuk `manual_adjustment`, atau `"stock_receipt"` + `int` ID untuk penerimaan.)*

---

## 6. Kontrak Error & Warning Lengkap

### 6.1 Matriks Endpoint yang Mengembalikan Warning Modal
| Endpoint | `ZERO_COST_CONFIRMATION_REQUIRED` | `BELOW_COST_CONFIRMATION_REQUIRED` |
| --- | --- | --- |
| `POST /api/v1/admin/products` | Tidak (tidak ada field modal) | Tidak (modal belum ada/`null`) |
| `PATCH /api/v1/admin/products/{id}` | Tidak | **Ya** (jika `latest_cost_piece != null` dan harga/isi dus berubah) |
| `POST /api/v1/admin/inventory/initial-stock` | **Ya** | **Ya** |
| `POST /api/v1/admin/inventory/restock` | **Ya** | **Ya** (jika `latest_cost_piece` masih `null` atau `set_as_latest_cost: true`) |
| `PATCH /api/v1/admin/products/{id}/cost` | **Ya** | **Ya** |

### 6.2 Urutan Evaluasi Warning
Jika kondisi modal nol dan kondisi lain terjadi bersamaan pada request yang sama:
1. **`ZERO_COST_CONFIRMATION_REQUIRED` diperiksa terlebih dahulu.**
2. Setelah `acknowledge_zero_cost: true` diberikan (atau modal `> 0.00`), barulah **`BELOW_COST_CONFIRMATION_REQUIRED`** diperiksa.
*(Tidak ada respons error yang menggabungkan kedua kode sekaligus; keduanya ditangani bertahap sebelum data disimpan.)*

### 6.3 Contoh JSON Error & Warning Aktual

1. **`BELOW_COST_CONFIRMATION_REQUIRED` (`422`):**
```json
{
  "success": false,
  "error": {
    "code": "BELOW_COST_CONFIRMATION_REQUIRED",
    "message": "Harga jual berada di bawah modal acuan terbaru. Konfirmasi untuk melanjutkan.",
    "details": {
      "warnings": [
        {
          "product_id": 10,
          "item_code": "KT-EDU-01",
          "name": "Puzzle Kayu Angka",
          "latest_cost_piece": "14500.00",
          "pieces_per_box": 12,
          "expected_box_cost": "174000.00",
          "selling_price_piece": "15000.00",
          "selling_price_box": "170000.00",
          "piece_below_cost": false,
          "box_below_cost": true
        }
      ]
    }
  }
}
```

2. **`ZERO_COST_CONFIRMATION_REQUIRED` (`422`):**
```json
{
  "success": false,
  "error": {
    "code": "ZERO_COST_CONFIRMATION_REQUIRED",
    "message": "Harga modal nol memerlukan konfirmasi eksplisit.",
    "details": {
      "product_ids": [10]
    }
  }
}
```

3. **`VERSION_CONFLICT` (`409` pada `PATCH /admin/products/{id}/cost`):**
```json
{
  "success": false,
  "error": {
    "code": "VERSION_CONFLICT",
    "message": "Data barang telah diubah oleh admin lain. Muat ulang data terbaru sebelum menyimpan.",
    "details": {
      "current_version": 2,
      "current_product": {
        "id": 10,
        "item_code": "KT-EDU-01",
        "name": "Puzzle Kayu Angka",
        "pieces_per_box": 12,
        "selling_price_piece": "15000.00",
        "selling_price_box": "170000.00",
        "sellable_stock": 24,
        "latest_cost_piece": "14000.00",
        "has_stock_history": true,
        "is_active": true,
        "version": 2,
        "created_at": "2026-12-14T08:00:00+00:00",
        "updated_at": "2026-12-14T09:35:00+00:00"
      }
    }
  }
}
```

4. **`PIECES_PER_BOX_CONFLICT` (`409`):**
```json
{
  "success": false,
  "error": {
    "code": "PIECES_PER_BOX_CONFLICT",
    "message": "Konfigurasi isi dus produk telah berubah sejak preview. Periksa ulang sebelum menyimpan.",
    "details": {
      "product_id": 10,
      "item_code": "KT-EDU-01",
      "expected_pieces_per_box": 12,
      "current_pieces_per_box": 24
    }
  }
}
```

5. **`IDEMPOTENCY_CONFLICT` (`409`):**
```json
{
  "success": false,
  "error": {
    "code": "IDEMPOTENCY_CONFLICT",
    "message": "Idempotency key sudah digunakan dengan payload yang berbeda."
  }
}
```

6. **`INITIAL_STOCK_NOT_ALLOWED` (`422`):**
```json
{
  "success": false,
  "error": {
    "code": "INITIAL_STOCK_NOT_ALLOWED",
    "message": "Stok awal hanya dapat diinput satu kali untuk produk yang belum memiliki histori persediaan.",
    "details": {
      "products": [
        {
          "id": 10,
          "item_code": "KT-EDU-01",
          "name": "Puzzle Kayu Angka"
        }
      ]
    }
  }
}
```

7. **`VALIDATION_ERROR` (`422`):**
```json
{
  "success": false,
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "Data yang dikirim tidak valid.",
    "details": {
      "items.0.input_quantity": [
        "The items.0.input_quantity field must be at least 1."
      ]
    }
  }
}
```

---

## 7. Pembaruan Tahap 4B (Stok Tidak Layak Jual & Penyesuaian Fisik)
- **Detail Admin & Sales (`GET /api/v1/inventory/products*`):** Keduanya kini menerima `sellable_stock`, `reserved_stock`, dan `available_stock` (`sellable_stock - reserved_stock`). Respons `administrator` menyertakan `unsellable_stock`, `latest_cost_piece`, `has_stock_history`, `can_delete`, dan `delete_block_reason`. Respons `sales` tetap **tidak** menyertakan `unsellable_stock` maupun field modal.
- `GET /api/v1/admin/inventory/movements` mendukung filter tambahan `stock_bucket` (`"sellable"` | `"unsellable"`) serta `movement_type` Tahap 4B (`mark_unsellable`, `receive_unsellable`, `restore_sellable`, `write_off_unsellable`, `stock_adjustment`).
- Kontrak lengkap operasi kondisi dan penyesuaian fisik ada di [`docs/frontend-stock-condition-handoff.md`](frontend-stock-condition-handoff.md).
