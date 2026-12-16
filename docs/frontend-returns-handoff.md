# Frontend Handoff: Retur Penjualan, Refund Manual, & Pemeriksaan Barang (Tahap 6B)

Dokumen ini menjelaskan kontrak API aktual untuk alur retur penjualan pada Kelvin Toys Laravel API.

---

## 1. Kebijakan & Batasan Tahap 6B

1. **Aktor & Otorisasi:**
   - Hanya `administrator` yang dapat membuat retur, mencatat refund manual, memeriksa barang kembali, dan mengambil data **Bukti Retur**.
   - `sales` hanya dapat membaca `GET /api/v1/returns` dan `GET /api/v1/returns/{id}` untuk penjualan miliknya (`sales_owner_id`) **tanpa** field modal/HPP (`cost_reversal_total`, `unit_cost_snapshot`, `cost_reversal_amount`).
2. **Referensi Wajib & Immutability:**
   - Retur wajib merujuk penjualan final (`sale_id`) dan baris item penjualan (`sale_item_id`).
   - Penjualan asal, pembayaran asal, dan invoice penjualan asal **tidak diubah** oleh retur.
   - Dokumen retur yang sudah `posted`, settlement refund, maupun catatan inspeksi bersifat **immutable** (tidak ada edit/hapus). Karena belum ada fitur pembatalan/koreksi dokumen posted pada tahap ini, UI wajib menampilkan **confirmation preview** sebelum submit.
   - Belum mendukung penukaran barang, retur tanpa barang kembali, goodwill refund, cicilan refund, atau penghapusan otomatis.
3. **Satuan & Rounding:**
   - Semua jumlah retur dan inspeksi menggunakan **integer pcs** (penjualan `box` dapat diretur sebagian dalam `pcs`).
   - Semua nominal uang berupa **decimal string** (contoh `"33.33"`).
   - Aturan rounding kumulatif (tanpa pembagian float):
     - `cumulative_refund_target = round_half_up(original_net_line_amount * cumulative_returned_pcs / original_sold_pcs)`
     - `refund_current = cumulative_refund_target - refund_already_posted_for_line`
     - `gross_return_current = round_half_up(original_gross_line_amount * cumulative_returned_pcs / original_sold_pcs) - gross_already_posted`
     - `discount_allocated = gross_return_current - refund_current` (residual menjaga `gross - discount == net` dan total retur penuh tepat sama dengan `original_net_line_amount`).
4. **Status Terpisah:**
   - `status`: `"posted"`
   - `inspection_status`: `"pending"` | `"partial"` | `"completed"`
   - `refund_status`: `"not_required"` (jika `refund_due == "0.00"`) | `"pending"` | `"settled"`
   - `overall_status`: `"completed"` hanya jika `inspection_status == "completed"` **dan** `refund_status` adalah `"settled"` atau `"not_required"`; selain itu `"open"`.
5. **Stok `return_pending_inspection`:**
   - Barang retur yang baru di-post masuk ke bucket `return_pending_inspection` (tidak menambah `sellable_stock` / `available_stock`, tidak bisa di-booking/hold, dan tidak otomatis masuk `unsellable_stock`).
   - Saat admin melakukan pemeriksaan kondisi, barang dipindahkan secara atomik ke `sellable_stock` dan/atau `unsellable_stock`. Jika ada qty yang masuk `sellable_stock`, backend memancarkan event realtime `InventoryAvailabilityChanged` (`reason: "return_inspection_sellable"`) setelah commit. Produk nonaktif tetap boleh diperiksa, namun statusnya tetap nonaktif.

---

## 2. Daftar Endpoint

### A. Lookup Penjualan yang Dapat Diretur (Admin)
```http
GET /api/v1/admin/returns/returnable-sales?per_page=25&search=&date_from=&date_to=
GET /api/v1/admin/sales/{saleId}/returnable
```
Mengembalikan daftar/detail penjualan beserta `gross_sale`, `posted_return_value`, `net_sales`, `refund_due`, `refund_paid`, `pending_refund`, serta per baris: `sold_pieces`, `previously_returned_pieces`, `remaining_returnable_pieces`.

### B. Preview Retur (Admin, Read-Only)
```http
POST /api/v1/admin/sales/{saleId}/returns/preview
```
Request:
```json
{
  "items": [
    { "sale_item_id": 10, "return_pieces": 1 }
  ]
}
```
Respons `200 OK` berisi `data.preview` dengan:
- `sale` (ringkasan `gross_sale`, `posted_return_value`, `net_sales`, `refund_due`, `refund_paid`, `pending_refund`)
- `rounding_rule`: `"cumulative_half_up_to_cents_with_discount_residual"`
- `lines`: array rincian per baris termasuk `sold_pieces`, `previously_returned_pieces`, `remaining_returnable_pieces`, `return_pieces`, `gross_return_amount`, `discount_allocated`, `net_refund_amount`, `unit_cost_snapshot`, `cost_reversal_amount`
- `totals`: `total_returned_pieces`, `gross_return_total`, `discount_allocated_total`, `refund_due`, `refund_required`, `cost_reversal_total`
- `preview_fingerprint` (SHA-256 64 karakter, wajib dikirim saat `POST` retur).

### C. Post Penerimaan Retur (Admin, Idempotent)
```http
POST /api/v1/admin/sales/{saleId}/returns
```
Request:
```json
{
  "idempotency_key": "rtn-20261215-001",
  "preview_fingerprint": "<64-char-sha256-from-preview>",
  "reason": "Rusak 1 pcs saat pengiriman",
  "notes": "Barang diterima di gudang",
  "items": [
    { "sale_item_id": 10, "return_pieces": 1 }
  ]
}
```
- Respons pertama: `201 Created` (`idempotent_replay: false`).
- Replay key + payload sama: `200 OK` (`idempotent_replay: true`).
- Jika state retur berubah setelah preview: `409 RETURN_PREVIEW_STALE` disertai `details.preview` terbaru.

### D. Contoh Kasus Retur Sebagian dengan Diskon
Penjualan asal 1 dus (3 pcs), harga dus `"130.00"`, diskon baris `"30.00"`, sehingga `original_net_line_amount = "100.00"`.
1. **Retur 1 pcs pertama:**
   - `gross_return_amount = "43.33"`, `discount_allocated = "10.00"`, `net_refund_amount = "33.33"`.
2. **Retur 2 pcs sisanya:**
   - Kumulatif 3/3 = `"100.00"` → `net_refund_amount = "100.00" - "33.33" = "66.67"`, `gross_return_amount = "86.67"`, `discount_allocated = "20.00"`.
   - Total pengembalian tepat `"100.00"` tanpa selisih pembulatan.

### E. Daftar & Detail Retur (Admin & Sales)
```http
GET /api/v1/returns?per_page=25&sale_id=&inspection_status=&refund_status=&search=&date_from=&date_to=
GET /api/v1/returns/{returnId}
```

### F. Catat Refund Manual (Admin, Idempotent, 1x Settlement Penuh)
```http
POST /api/v1/admin/returns/{returnId}/refund
```
Request:
```json
{
  "idempotency_key": "rfd-20261215-001",
  "expected_version": 1,
  "cash_amount": "20000.00",
  "transfer_amount": "30000.00",
  "transfer_reference": "BCA-RFD-001",
  "notes": "Refund campuran disetujui"
}
```
- `cash_amount + transfer_amount` wajib tepat sama dengan `refund_due` (jika tidak: `422 INVALID_REFUND_AMOUNT`).
- Metode (`cash` | `transfer` | `mixed`) diturunkan backend.
- Jika `refund_status == "not_required"`: `422 REFUND_NOT_REQUIRED`.
- Jika sudah pernah di-refund (termasuk dengan key berbeda): `409 RETURN_ALREADY_REFUNDED`.

### G. Pemeriksaan Kondisi Barang Kembali (Admin, Idempotent, Bertahap)
```http
POST /api/v1/admin/returns/{returnId}/inspect
```
Request:
```json
{
  "idempotency_key": "insp-20261215-001",
  "expected_version": 2,
  "notes": "Cek fisik tahap 1",
  "items": [
    {
      "sales_return_item_id": 15,
      "sellable_pieces": 2,
      "unsellable_pieces": 1,
      "condition_notes": "1 pcs penyok"
    }
  ]
}
```
- `sellable_pieces + unsellable_pieces` harus `> 0` dan `<= pending_inspection_pieces` (jika berlebih: `422 INSPECTION_QTY_EXCEEDED`).

### H. Data Bukti Retur (Admin, Tanpa Modal/HPP/Profit)
```http
GET /api/v1/admin/returns/{returnId}/receipt
```
Mengembalikan payload berlabel `document_title: "Bukti Retur"` dengan identitas toko (`config/invoice.php`), referensi retur & penjualan, customer, sales asal, admin pemroses, item retur, status inspeksi, status refund, dan detail refund jika sudah `settled` — **tanpa** `cost_reversal_total` maupun `unit_cost_snapshot`.
