# Frontend Orders & Stock Reservation Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini adalah panduan mandiri (*self-contained*) untuk modul **Tahap 5A: Draft Pesanan, Konfirmasi Sales, Booking Stok (`reserved_stock`), Revisi & Pembatalan Admin** berdasarkan implementasi aktual backend Laravel.

> **Belum Tersedia pada Tahap 5A:** Pembayaran, finalisasi penjualan/invoice, diskon, retur/refund, laporan laba, expiry booking otomatis, WebSocket, dan penghapusan data 3 bulan.

---

## 1. Lifecycle Status & Aturan Stok

- **Status Pesanan (`orders.status`):**
  - `"draft"`: Draft pesanan dapat memiliki **temporary hold** sementara (`stock_holds`, TTL `180` detik) melalui endpoint live hold (`/hold-line`, `/hold/heartbeat`, `/hold/reacquire`, `/hold/release`). Hold yang kedaluwarsa otomatis tidak mengurangi `available_stock`. Lihat [`docs/frontend-live-hold-handoff.md`](frontend-live-hold-handoff.md).
  - `"confirmed"`: Pesanan sudah dikonfirmasi dan **menahan booking stok (`reserved_stock += total_pieces`)**. `sellable_stock` belum berkurang. Sales **tidak** dapat mengubah atau membatalkan pesanan setelah `confirmed`.
  - `"cancelled"`: Pesanan dibatalkan oleh `administrator`. Jika sebelumnya `confirmed`, seluruh booking aktif dilepaskan tepat satu kali (`reserved_stock -= reserved_pieces`), dan `sellable_stock` tidak bertambah.
  - `"finalized"`: Pesanan sudah difinalisasi menjadi penjualan (`sale_id` tersedia di detail pesanan). Tidak dapat direvisi atau dibatalkan lewat endpoint order. Lihat [`docs/frontend-finalization-handoff.md`](frontend-finalization-handoff.md).
- **Rumus Ketersediaan:**
  - `available_stock = sellable_stock - reserved_stock` (selalu integer `pcs`).
  - Barang rusak (`unsellable_stock`) tidak termasuk `available_stock`.
- **Ketahanan Booking:** Booking aktif **tidak** hilang saat akun `sales` logout atau dinonaktifkan, dan **tidak** memiliki expiry otomatis.

---

## 2. Daftar Endpoint

| Method | Endpoint | Akses | Keterangan |
| --- | --- | --- | --- |
| `GET` | `/api/v1/orders` | `administrator`, `sales` | Daftar pesanan paginated (`sales` hanya melihat miliknya) |
| `GET` | `/api/v1/orders/{id}` | `administrator`, `sales` | Detail pesanan + items (`sales` ditolak `403` untuk pesanan sales lain) |
| `POST` | `/api/v1/orders` | `administrator`, `sales` | Buat `draft` pesanan (wajib `idempotency_key`) |
| `PATCH` | `/api/v1/orders/{id}` | `administrator`, `sales` | Ubah `draft` pesanan (wajib `version`) |
| `POST` | `/api/v1/orders/{id}/confirm` | `administrator`, `sales` | Konfirmasi `draft` -> `confirmed` + booking stok atomik (wajib `idempotency_key` & `version`) |
| `PATCH` | `/api/v1/admin/orders/{id}` | `administrator` | Revisi pesanan `confirmed` (wajib `idempotency_key`, `version`, `reason`) |
| `POST` | `/api/v1/admin/orders/{id}/cancel` | `administrator` | Batalkan pesanan `draft` / `confirmed` (wajib `idempotency_key`, `version`, `reason`) |
| `GET` | `/api/v1/products/{id}/bookings` | `administrator`, `sales` | Ringkasan booking produk (`sales_name` & `reserved_pieces` saja) |

---

## 3. Customer, Item, Harga, & Batas Baris

- **Customer Snapshot (`customer_id` / `customer_name`):**
  - Jika `customer_id` diisi: backend memverifikasi customer master aktif (`is_active = true`), menyetel `customer_type = "master"` dan mengambil `customer_name_snapshot` dari master.
  - Jika `customer_id` kosong dan `customer_name` diisi: backend menyetel `customer_type = "manual"` dan `customer_name_snapshot` (tanpa mencocokkan otomatis ke master).
  - Pada `draft`, customer boleh kosong; namun saat **`confirm` wajib ada** customer aktif atau `customer_name` manual (`422 CUSTOMER_REQUIRED`).
  - Perubahan nama/status master customer di masa depan tidak mengubah `customer_name_snapshot` pesanan yang sudah ada.
- **Item & Duplikasi:**
  - `items` minimal `1`, maksimal sesuai `ORDER_MAX_ITEMS` (default `100` — berbeda dari batas cetak invoice 15 baris per halaman).
  - Produk yang sama **tidak boleh** muncul lebih dari 1x dalam satu pesanan (`422 DUPLICATE_ORDER_PRODUCT`).
  - `input_unit`: `"pcs"` | `"box"`; `input_quantity`: integer `>= 1`.
  - `unit_price_snapshot` dan `line_total` / `total_amount` dikirim sebagai **decimal string** (2 angka di belakang koma).

---

## 4. Kontrak Request & Response Utama

### 4.1 Buat Draft (`POST /api/v1/orders`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440201",
  "customer_id": 1,
  "customer_name": null,
  "notes": "Kirim pagi",
  "items": [
    {
      "product_id": 10,
      "input_quantity": 2,
      "input_unit": "box"
    }
  ]
}
```
*(Respons `201 Created`: `data.order` dengan `status: "draft"`, `version: 1`, `idempotent_replay: false`.)*

### 4.2 Konfirmasi Draft (`POST /api/v1/orders/{id}/confirm`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440202",
  "version": 1
}
```
- Jika harga jual atau `pieces_per_box` master berubah sejak draft dibuat -> **`409 ORDER_SNAPSHOT_CONFLICT`** berisi `error.details.changes` (`old_pieces_per_box`, `current_pieces_per_box`, `old_unit_price`, `current_unit_price`). Alur retry terkontrol: muat ulang preview/update draft (`PATCH /api/v1/orders/{id}`), lalu kirim ulang `/confirm` dengan `idempotency_key` baru dan `version` terbaru.
- Jika stok tersedia kurang -> **`422 INSUFFICIENT_AVAILABLE_STOCK`** berisi `sellable_stock`, `reserved_stock`, `available_stock`, `requested_pieces`.

### 4.3 Revisi Admin (`PATCH /api/v1/admin/orders/{id}`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440203",
  "version": 2,
  "reason": "Penyesuaian jumlah atas permintaan toko",
  "items": [
    {
      "product_id": 10,
      "input_quantity": 3,
      "input_unit": "box",
      "expected_pieces_per_box": 10,
      "expected_unit_price": "95000.00"
    }
  ]
}
```
- Baris dengan `product_id` & `input_unit` yang sama mempertahankan `unit_price_snapshot` dan `snapshot_pieces_per_box` lama.
- Baris baru atau yang berubah `input_unit` mengambil harga/konversi master terbaru (jika `expected_*` dikirim dan berbeda -> `409 ORDER_SNAPSHOT_CONFLICT`).
- `owner` pesanan tetap **sales originator** (tidak diganti oleh admin perevisi).

### 4.4 Pembatalan Admin (`POST /api/v1/admin/orders/{id}/cancel`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440204",
  "version": 3,
  "reason": "Dibatalkan oleh pelanggan"
}
```

### 4.5 Ringkasan Booking Produk (`GET /api/v1/products/{id}/bookings`)
```json
{
  "success": true,
  "data": {
    "product": {
      "id": 10,
      "item_code": "KT-RES-01",
      "name": "Mainan Pesanan",
      "sellable_stock": 10,
      "reserved_stock": 6,
      "available_stock": 4
    },
    "bookings": [
      {
        "sales_name": "Sales Satu",
        "reserved_pieces": 6
      }
    ]
  }
}
```
*(Tidak memuat nama customer, harga, atau ID pesanan sales lain.)*

---

## 5. Daftar & Filter Pesanan (`GET /api/v1/orders`)
- `per_page` (`1`–`100`, default `25`), `page`
- `status`: `"draft"` | `"confirmed"` | `"cancelled"`
- `owner_id` (khusus `administrator`; untuk `sales` server memaksa `owner_id = user.id`)
- `customer_id`, `search` (`order_number` atau `customer_name_snapshot`), `date_from`, `date_to` (`YYYY-MM-DD`).

---

## 6. Perubahan Kontrak Inventory & Stock Condition
- **`GET /api/v1/inventory/products*`:**
  - `sales` & `administrator` kini sama-sama menerima `sellable_stock`, `reserved_stock`, dan `available_stock` (`sellable_stock - reserved_stock`). `sales` tetap **tidak** menerima `unsellable_stock` maupun `latest_cost_piece`.
- **`mark-unsellable` (`POST /api/v1/admin/inventory/operations/mark-unsellable`):**
  - Hanya dapat memindahkan stok dari `available_stock` (bukan stok yang sedang dibooking). Jika kurang -> `422 INSUFFICIENT_STOCK`.
- **`adjust` (`POST /api/v1/admin/inventory/operations/adjust`):**
  - Pada bucket `sellable`, jika `counted_physical_qty < reserved_stock` -> ditolak `422 ADJUSTMENT_BELOW_RESERVED_STOCK` dengan pesan `"Selesaikan atau revisi booking terkait terlebih dahulu."`.
