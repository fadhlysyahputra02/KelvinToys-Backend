# Frontend Stock Condition & Adjustment Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini adalah panduan mandiri (*self-contained*) untuk modul **Tahap 4B: Stok Tidak Layak Jual (`unsellable_stock`), Perpindahan Kondisi Barang, dan Penyesuaian Stok Fisik** berdasarkan implementasi aktual backend Laravel.

> **Batasan Tahap 4B:**
> - **Belum tersedia:** Booking/pesanan, penjualan, retur pelanggan, refund, supplier/PO, laporan laba, serta laporan valuasi/biaya kerusakan.
> - **Kebijakan Modal & Laporan:** Seluruh operasi Tahap 4B **tidak mengubah `latest_cost_piece`**, tidak menghitung ulang penerimaan historis, dan tidak memasukkan nilai kerusakan ke laba kotor.
> - **Akses Role:** Seluruh endpoint operasi di bawah ini **khusus `administrator`** (`sales` ditolak `403 FORBIDDEN`). Response `sales` pada `/api/v1/inventory/products*` tetap hanya berisi `sellable_stock` tanpa `unsellable_stock` maupun `latest_cost_piece`.

---

## 1. Daftar Endpoint Tahap 4B

| Method | Endpoint | Keterangan |
| --- | --- | --- |
| `POST` | `/api/v1/admin/inventory/operations/mark-unsellable` | Pindah `sellable_stock` -> `unsellable_stock` |
| `POST` | `/api/v1/admin/inventory/operations/receive-unsellable` | Terima barang datang langsung rusak (`+unsellable_stock`) |
| `POST` | `/api/v1/admin/inventory/operations/restore-sellable` | Pindah `unsellable_stock` -> `sellable_stock` |
| `POST` | `/api/v1/admin/inventory/operations/write-off-unsellable` | Buang/keluarkan barang rusak (`-unsellable_stock`) |
| `POST` | `/api/v1/admin/inventory/operations/adjust` | Penyesuaian stok fisik (`sellable` atau `unsellable`) |
| `GET` | `/api/v1/admin/inventory/operations` | Daftar operasi kondisi/penyesuaian (paginated, filterable) |
| `GET` | `/api/v1/admin/inventory/operations/{id}` | Detail operasi beserta `movements` |

> **Aturan Produk Aktif/Terhapus:** Seluruh 5 operasi di atas hanya memproses produk yang masih ada dan berstatus **aktif** (`is_active = true`). Produk nonaktif ditolak `422 PRODUCT_INACTIVE`; produk yang sudah dihapus ditolak `404 PRODUCT_NOT_FOUND`.

---

## 2. Operasi A–D (Perpindahan Kondisi & Penerimaan/Pembuangan Rusak)

### 2.1 Pengaruh Saldo per Operasi
| Operasi | `operation_type` | `sellable_stock` | `unsellable_stock` | Total Fisik | Movement Dibuat |
| --- | --- | --- | --- | --- | --- |
| **A. Mark Unsellable** | `"mark_unsellable"` | `- total_pieces` | `+ total_pieces` | Tetap | 2 movement berpasangan (`pair_group_id` sama) |
| **B. Receive Unsellable** | `"receive_unsellable"` | Tetap | `+ total_pieces` | `+ total_pieces` | 1 movement (`unsellable`) |
| **C. Restore Sellable** | `"restore_sellable"` | `+ total_pieces` | `- total_pieces` | Tetap | 2 movement berpasangan (`pair_group_id` sama) |
| **D. Write-Off Unsellable** | `"write_off_unsellable"` | Tetap | `- total_pieces` | `- total_pieces` | 1 movement (`unsellable`) |

### 2.2 Request Body (A–D)
| Field | Tipe | Required | Batasan |
| --- | --- | --- | --- |
| `idempotency_key` | `string` | Wajib | Min `8`, maks `128` karakter |
| `product_id` | `int` | Wajib | Integer `>= 1` |
| `input_quantity` | `int` | Wajib | Integer `1`..`1000000` (dalam `input_unit`) |
| `input_unit` | `string` | Wajib | Enum: `"pcs"` \| `"box"` |
| `expected_pieces_per_box` | `int\|null` | Opsional | Integer `1`..`1000000`; diperiksa jika `input_unit = "box"` (`409 PIECES_PER_BOX_CONFLICT` jika berubah) |
| `reason` | `string` | Wajib | Min `3`, maks `500` karakter |
| `external_reference` | `string\|null` | Opsional | Maks `120` karakter (teks referensi eksternal sederhana) |
| `correction_of_operation_id` | `int\|null` | Opsional | ID `stock_operations` sebelumnya jika merupakan koreksi |

```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440101",
  "product_id": 10,
  "input_quantity": 1,
  "input_unit": "box",
  "expected_pieces_per_box": 12,
  "reason": "Dus penyok di gudang",
  "external_reference": null
}
```

---

## 3. Operasi E: Penyesuaian Stok Fisik (`POST /api/v1/admin/inventory/operations/adjust`)

- Admin memilih **satu kelompok** (`"sellable"` atau `"unsellable"`) dan memasukkan `counted_physical_qty` (**selalu dalam satuan `pcs`**, integer `>= 0`).
- Frontend menampilkan saldo sistem dan selisih sebagai **preview saja**; backend menghitung `delta_pieces = counted_physical_qty - current_bucket_balance` sendiri.
- Jika `delta_pieces === 0`: server tetap mencatat dokumen `StockOperation` (`no_op: true`, `delta_pieces: 0`) dan `AuditLog`, **tanpa** membuat `StockMovement` palsu.

### Request Body (`adjust`)
| Field | Tipe | Required | Batasan |
| --- | --- | --- | --- |
| `idempotency_key` | `string` | Wajib | Min `8`, maks `128` karakter |
| `product_id` | `int` | Wajib | Integer `>= 1` |
| `stock_bucket` | `string` | Wajib | Enum: `"sellable"` \| `"unsellable"` |
| `counted_physical_qty` | `int` | Wajib | Integer `0`..`100000000` (dalam `pcs`) |
| `expected_version` | `int` | Wajib | `version` produk saat form dibuka |
| `expected_system_balance` | `int` | Wajib | Saldo bucket saat form dibuka |
| `reason` | `string` | Wajib | Min `3`, maks `500` karakter |
| `external_reference` | `string\|null` | Opsional | Maks `120` karakter |
| `correction_of_operation_id` | `int\|null` | Opsional | ID operasi yang dikoreksi |

---

## 4. Respons Sukses (`201 Created` / Replay `200 OK`)

```json
{
  "success": true,
  "data": {
    "operation": {
      "id": 5,
      "operation_number": "OPR-20261214134000-XY12AB",
      "operation_type": "mark_unsellable",
      "product_id": 10,
      "product": {
        "id": 10,
        "item_code": "KT-COND-01",
        "name": "Mainan Kondisi"
      },
      "stock_bucket": null,
      "input_quantity": 1,
      "input_unit": "box",
      "snapshot_pieces_per_box": 12,
      "total_pieces": 12,
      "counted_physical_qty": null,
      "system_balance_before": null,
      "system_balance_after": null,
      "delta_pieces": null,
      "no_op": false,
      "reason": "Dus penyok di gudang",
      "external_reference": null,
      "correction_of_operation_id": null,
      "actor": {
        "id": 1,
        "name": "Admin Utama",
        "username": "admin_kelvin"
      },
      "posted_at": "2026-12-14T13:40:00+00:00",
      "created_at": "2026-12-14T13:40:00+00:00",
      "movements": [
        {
          "id": 21,
          "product_id": 10,
          "stock_bucket": "sellable",
          "movement_type": "mark_unsellable",
          "quantity_delta": -12,
          "balance_before": 30,
          "balance_after": 18,
          "reference_type": "stock_operation",
          "reference_id": 5,
          "pair_group_id": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d"
        },
        {
          "id": 22,
          "product_id": 10,
          "stock_bucket": "unsellable",
          "movement_type": "mark_unsellable",
          "quantity_delta": 12,
          "balance_before": 0,
          "balance_after": 12,
          "reference_type": "stock_operation",
          "reference_id": 5,
          "pair_group_id": "9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d"
        }
      ]
    },
    "product": {
      "id": 10,
      "item_code": "KT-COND-01",
      "name": "Mainan Kondisi",
      "pieces_per_box": 12,
      "selling_price_piece": "15000.00",
      "selling_price_box": "170000.00",
      "sellable_stock": 18,
      "unsellable_stock": 12,
      "latest_cost_piece": null,
      "has_stock_history": true,
      "can_delete": false,
      "delete_block_reason": "Barang sudah memiliki stok atau riwayat penggunaan.",
      "is_active": true,
      "version": 2
    },
    "idempotent_replay": false
  }
}
```
- **Replay:** Jika request dengan `idempotency_key` dan payload sama dikirim ulang setelah sukses, server mengembalikan **`200 OK`** dan **`idempotent_replay: true`** (dicek **sebelum** validasi `expected_version` / saldo terbaru).

---

## 5. Daftar, Filter, Error, & Prosedur Koreksi

### 5.1 Query Params Daftar Operasi (`GET /api/v1/admin/inventory/operations`)
- `per_page` (`1`–`100`, default `25`), `page`
- `product_id` (`int`)
- `operation_type`: `"mark_unsellable"` | `"receive_unsellable"` | `"restore_sellable"` | `"write_off_unsellable"` | `"stock_adjustment"`
- `stock_bucket`: `"sellable"` | `"unsellable"` (Catatan: operasi transfer A/C memiliki `stock_bucket = null`; gunakan `GET /api/v1/admin/inventory/movements?stock_bucket=...` untuk melihat seluruh mutasi per bucket.)
- `date_from`, `date_to` (`YYYY-MM-DD`, timezone server)

### 5.2 Kode Error Utama
| HTTP | `error.code` | Keterangan |
| --- | --- | --- |
| `422` | `INSUFFICIENT_STOCK` | Saldo `available_stock` (`sellable - reserved`) atau `unsellable` tidak cukup (`details.stock_bucket`, `available`, `requested`) |
| `422` | `ADJUSTMENT_BELOW_RESERVED_STOCK` | `counted_physical_qty` pada bucket `sellable` lebih kecil dari `reserved_stock` (`"Selesaikan atau revisi booking terkait terlebih dahulu."`) |
| `409` | `STOCK_SNAPSHOT_CONFLICT` | `expected_version` atau `expected_system_balance` basi (`details.current_version`, `current_bucket_balance`, `current_sellable_stock`, `current_unsellable_stock`) |
| `409` | `PIECES_PER_BOX_CONFLICT` | `expected_pieces_per_box` berbeda dengan master produk |
| `409` | `IDEMPOTENCY_CONFLICT` | `idempotency_key` sama dengan payload berbeda |
| `422` | `PRODUCT_INACTIVE` | Produk nonaktif tidak dapat diproses |
| `404` | `PRODUCT_NOT_FOUND` | Produk tidak ditemukan atau sudah dihapus |
| `422` | `VALIDATION_ERROR` | Input tidak valid (mis. `counted_physical_qty < 0`) |
| `403` | `FORBIDDEN` | Diakses oleh `sales` |

### 5.3 Prosedur Koreksi Operasi yang Salah
Dokumen operasi dan ledger **tidak dapat diedit atau dihapus**. Jika terjadi kesalahan input:
1. Catat ID operasi lama (`stock_operations.id`).
2. Buat operasi baru yang mengembalikan atau menyesuaikan saldo (mis. `restore-sellable` untuk membatalkan `mark-unsellable`, atau `adjust` dengan hitungan fisik yang benar).
3. Isi `correction_of_operation_id` dengan ID operasi lama dan jelaskan alasannya di `reason`.
