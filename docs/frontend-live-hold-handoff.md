# Frontend Live Temporary Hold & Realtime Inventory Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini adalah panduan mandiri (*self-contained*) untuk integrasi **Auto Temporary Stock Hold pada Draft Pesanan** dan **Realtime Inventory Updates (Laravel Reverb)** di Flutter Web dan Flutter Android berdasarkan implementasi aktual backend Laravel.

---

## 1. Konsep & Aturan Utama

- **Temporary Hold vs Confirmed Reservation:**
  - **Temporary Hold (`stock_holds`):** Terkait draft pesanan (`status: "draft"`), memiliki `expires_at` dari server (`ORDER_HOLD_TTL_SECONDS`, default **`180` detik**), dan diperpanjang dengan heartbeat (rekomendasi **`45` detik** saat form aktif).
  - **Confirmed Reservation (`stock_reservations`):** Terkait pesanan `confirmed`, **tidak kedaluwarsa otomatis**, dan tetap aktif saat sales logout atau dinonaktifkan.
- **Rumus Ketersediaan:**
  `available_stock = sellable_stock - reserved_stock - temp_reserved_stock`
  *(Semua dalam integer `pcs`. Hold yang sudah melewati `expires_at` otomatis tidak dihitung dalam `temp_reserved_stock` walaupun job cleanup belum berjalan.)*
- **Konfirmasi:** Memindahkan temporary hold menjadi confirmed reservation secara atomik (tanpa double count).

---

## 2. Alur Endpoint Draft & Live Hold

### 2.1 Buat Draft Sekali (`POST /api/v1/orders`)
Boleh mengirim `items: []` (atau tanpa `items`) dan tanpa `customer_id`/`customer_name` untuk membuat draft shell sekali saat form dibuka:
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440301"
}
```
- **Respons (`201 Created`):** `data.order` (`status: "draft"`, `version: 1`, `hold_revision: 1`, `items: []`).

### 2.2 Set / Update Line + Hold (`PUT /api/v1/orders/{id}/hold-line`)
Mengirim **desired quantity ABSOLUT** (bukan increment). Mengirim `input_quantity: 0` menghapus baris dan melepas hold.
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440302",
  "version": 1,
  "product_id": 10,
  "input_quantity": 6,
  "input_unit": "pcs",
  "expected_pieces_per_box": 10,
  "expected_unit_price": "10000.00"
}
```
- **Respons Sukses (`200 OK`):**
  ```json
  {
    "success": true,
    "data": {
      "order": { "id": 1, "version": 2, "hold_revision": 2, "total_amount": "60000.00", "items": ["..."] },
      "hold": {
        "id": 5,
        "product_id": 10,
        "held_pieces": 6,
        "status": "active",
        "hold_revision": 2,
        "expires_at": "2026-12-14T15:03:00+00:00"
      },
      "max_available_pieces": 10,
      "server_time": "2026-12-14T15:00:00+00:00",
      "idempotent_replay": false
    }
  }
  ```
- **Jika Kenaikan Ditolak (`422 INSUFFICIENT_AVAILABLE_STOCK`):**
  - Line & hold valid sebelumnya **dipertahankan** oleh server.
  - `error.details` menyertakan `max_available_pieces`, `accepted_order`, `accepted_hold` (`null` jika sudah kedaluwarsa), dan `server_time`. Gunakan `accepted_order`/`accepted_hold` untuk menyinkronkan state UI tanpa menebak.

### 2.3 Heartbeat (`POST /api/v1/orders/{id}/hold/heartbeat`)
- **Request:** Body kosong `{}` (cukup auth cookie/CSRF untuk Web atau Bearer token untuk Android).
- **Perilaku:** Memperpanjang `expires_at` hold aktif milik draft **tanpa menaikkan `version` maupun `hold_revision`**.
- **Respons Sukses (`200 OK`):** `{ "success": true, "data": { "order_id": 1, "active_holds_count": 1, "expires_at": "...", "server_time": "..." } }`
- **Jika Sudah Kedaluwarsa (`409 HOLD_EXPIRED`):** Heartbeat **tidak** menghidupkan hold kedaluwarsa; UI harus menampilkan status expired dan menawarkan tombol **Reacquire**.

### 2.4 Reacquire Setelah Expired (`POST /api/v1/orders/{id}/hold/reacquire`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440303",
  "version": 2
}
```
- Mengambil ulang hold untuk seluruh `order_items` draft berdasarkan stok terbaru. Jika harga/isi dus master berubah -> `409 ORDER_SNAPSHOT_CONFLICT`. Jika stok tidak cukup -> `422 INSUFFICIENT_AVAILABLE_STOCK`.

### 2.5 Release Hold (`POST /api/v1/orders/{id}/hold/release`)
```json
{
  "hold_revision": 2
}
```
- Melepas seluruh hold aktif milik draft tanpa menghapus draft (idempotent).
- Jika `hold_revision` lebih kecil dari `order.hold_revision` saat ini -> **`409 HOLD_REVISION_CONFLICT`** (mencegah delayed release membatalkan hold yang lebih baru).

### 2.6 Confirm (`POST /api/v1/orders/{id}/confirm`)
- Memverifikasi seluruh hold masih aktif (`expires_at > server_time`). Jika ada yang expired/dilepas -> **`409 HOLD_EXPIRED`** (`error.details.expired_product_ids`, `server_time`).
- Jika aktif -> memindahkan hold menjadi `StockReservation` secara atomik.

---

## 3. Realtime Broadcasting (Laravel Reverb)

### 3.1 Konfigurasi Klien Publik (Jangan Simpan `REVERB_APP_SECRET` di Flutter!)
- **WebSocket URL Lokal:** `ws://localhost:8080/app/<REVERB_APP_KEY>` (atau `wss://` di production HTTPS).
- **Auth Endpoint:** `POST /broadcasting/auth` (di root URL, **bukan** `/api/v1/broadcasting/auth`).
  - **Flutter Web:** Gunakan `withCredentials = true` + header `X-XSRF-TOKEN` (sama seperti API Web).
  - **Flutter Android:** Kirim header `Authorization: Bearer <token>`.
- **Private Channels (gunakan strategi channel terpusat, jangan subscribe 10.000 channel):**
  - `private-inventory.updates` — disarankan untuk daftar stok/katalog.
  - `private-inventory.product.{productId}` — opsional saat user membuka detail 1 produk.
- **Nama Event:** `.inventory.availability_changed` (`inventory.availability_changed`).
- **Payload Event (aman, tanpa customer/order/modal):**
  ```json
  {
    "product_id": 10,
    "inventory_revision": 4,
    "reason": "hold_updated",
    "server_time": "2026-12-14T15:00:00+00:00"
  }
  ```
- **Rekonsiliasi & Anti-Out-of-Order:**
  - Abaikan event jika `event.inventory_revision <= local.inventory_revision`.
  - Ketika menerima event valid (atau saat WebSocket reconnect), panggil `GET /api/v1/inventory/products/{product_id}` (dan `/api/v1/products/{product_id}/bookings` jika panel booking sedang terbuka) untuk mengambil state terbaru yang sudah di-scope sesuai role.

### 3.2 Batasan Koneksi WebSocket & Sesi
- `/broadcasting/auth` memvalidasi sesi aktif (`auth:sanctum` + `auth.session_valid`).
- **Batasan Penting:** Pencabutan token/sesi (mis. sales login di perangkat lain atau dinonaktifkan) **tidak otomatis memutus koneksi WebSocket yang sudah terbuka di Reverb**. Koneksi baru/reconnect akan ditolak saat `/broadcasting/auth` (`401`), dan setiap HTTP API (termasuk `heartbeat`, `put hold-line`, `confirm`, dan fetch inventory) akan langsung menolak sesi lama (`401 SESSION_REPLACED` / `ACCOUNT_DISABLED`), sehingga client harus langsung menutup koneksi WebSocket saat menerima `401` dari API.

---

## 4. Menjalankan Proses Lokal (Pengujian 2 User Realtime)

1. **API Server:**
   ```bash
   php artisan serve --host=localhost --port=8000
   ```
2. **Reverb WebSocket Server** (pastikan `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST=localhost`, `REVERB_PORT=8080`, `REVERB_SCHEME=http` sudah diisi di `.env`):
   ```bash
   php artisan reverb:start
   ```
3. **Scheduler / Expiry Cleanup** (menjalankan `app:release-expired-holds` tiap menit):
   ```bash
   php artisan schedule:work
   ```
   *(Atau jalankan manual `php artisan app:release-expired-holds` untuk pengujian langsung.)*
4. *(Catatan: Event `InventoryAvailabilityChanged` memakai `ShouldBroadcastNow`, sehingga tidak memerlukan queue worker terpisah untuk broadcast.)*
