# Frontend Product Delete Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini menjadi acuan integrasi fitur **Hapus Barang Terbatas (Hard Delete Permanen)** pada menu **"Barang & Stok"** di Flutter Web dan Flutter Android.

---

## 1. Kebijakan & Aturan Bisnis

- **Akses:** Hanya `administrator` (`sales` ditolak `403 FORBIDDEN`).
- **Jenis Hapus:** **Hard delete permanen** — record produk yang memenuhi syarat benar-benar dihapus dari tabel `products`.
- **Kode Dapat Digunakan Kembali:** Setelah produk berhasil dihapus permanen, `item_code` tersebut **boleh digunakan kembali** untuk membuat produk baru. Produk baru akan mendapatkan **`id` baru** (tidak menghidupkan record lama dan tidak mewarisi riwayat lama).
- **Nonaktifkan Tetap Tersedia:** Untuk produk yang sudah memiliki stok atau histori operasional, gunakan `PATCH /api/v1/admin/products/{id}/status` (`is_active: false`).
- **Eligibility:**
  - **Boleh dihapus permanen:** Produk dengan `sellable_stock == 0`, `unsellable_stock == 0`, `has_stock_history == false`, dan tidak memiliki `stock_receipt_items`, `stock_movements`, `stock_operations`, maupun referensi operasional lain.
  - **Relasi Pendukung:** Jika produk hanya memiliki `product_cost_histories` (tanpa stok/penerimaan/movement/operasi), backend membersihkan `product_cost_histories` tersebut secara atomik saat hard delete, lalu mencatat ringkasan penghapusan di `audit_logs`.
  - **Ditolak (`422 PRODUCT_DELETE_BLOCKED`):** Produk dengan `sellable_stock != 0`, `unsellable_stock != 0`, atau pernah memiliki penerimaan/pergerakan/operasi stok (meskipun kedua saldo saat ini `0`).

---

## 2. Field Bantu pada Detail/List Admin (`GET /api/v1/inventory/products*`)

Response administrator menyertakan dua field bantu (dihitung O(1) tanpa N+1 query; **tidak** dikirim untuk `sales`):
- `can_delete` (`bool`): `true` jika `sellable_stock === 0 && has_stock_history === false`.
- `delete_block_reason` (`string|null`): `"Barang sudah memiliki stok atau riwayat penggunaan."` jika `can_delete == false`, atau `null` jika `true`.

> **Catatan:** Backend tetap memvalidasi ulang seluruh kondisi stok, ledger, penerimaan, dan `version` secara atomik dengan `lockForUpdate()` saat `DELETE` dipanggil.

---

## 3. Endpoint Hapus Barang

### `DELETE /api/v1/admin/products/{id}`

#### Request Body (Wajib `version`)
```json
{
  "version": 1
}
```

#### Respons Sukses (`200 OK`)
```json
{
  "success": true,
  "data": {
    "deleted": true,
    "id": 10,
    "item_code": "BNK-02"
  }
}
```

#### Respons Ditolak karena Sudah Dipakai (`422 Unprocessable Entity`)
```json
{
  "success": false,
  "error": {
    "code": "PRODUCT_DELETE_BLOCKED",
    "message": "Barang sudah memiliki stok atau riwayat penggunaan. Gunakan Nonaktifkan agar riwayat tetap tersimpan."
  }
}
```

#### Respons Konflik Versi (`409 Conflict`)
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
        "item_code": "BNK-02",
        "name": "Boneka 2",
        "version": 2
      }
    }
  }
}
```

#### Respons Lainnya
- `403 FORBIDDEN`: Jika dipanggil oleh `sales`.
- `404 NOT_FOUND`: Jika ID produk tidak ditemukan / sudah dihapus. Request lama yang memakai ID produk terhapus **tidak** dialihkan ke produk baru yang kebetulan memakai `item_code` yang sama.

---

## 4. Perilaku Replay Idempotency Setelah Produk Dihapus

- Jika client me-replay `idempotency_key` lama dari operasi `POST /api/v1/admin/products/unified` setelah produk tersebut dihapus permanen, backend mengembalikan **`410 Gone`** dengan kode **`IDEMPOTENCY_RESOURCE_DELETED`** (tidak membuat ulang produk):
  ```json
  {
    "success": false,
    "error": {
      "code": "IDEMPOTENCY_RESOURCE_DELETED",
      "message": "Barang dari hasil operasi sebelumnya telah dihapus. Gunakan idempotency_key baru untuk membuat barang baru.",
      "details": {
        "deleted_product_id": 10
      }
    }
  }
  ```
- Untuk membuat produk baru dengan `item_code` yang sama setelah penghapusan, frontend wajib menghasilkan **`idempotency_key` baru**.

---

## 5. Penanganan Record Soft-Delete Lama (Operasional Backend)

Kolom `deleted_at` dipertahankan sementara agar record soft-delete lama tidak berubah menjadi aktif secara otomatis. Pembersihan record soft-delete lama dilakukan secara terkontrol oleh operator melalui Artisan CLI (`app:purge-soft-deleted-products`), bukan oleh endpoint frontend.
