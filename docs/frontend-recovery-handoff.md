# Frontend Handoff: Request Recovery & Idempotency Saat Jaringan Terputus

Dokumen ini menjelaskan kontrak recovery ketika koneksi jaringan terputus di tengah pengiriman mutasi. Backend tetap **tidak mendukung transaksi offline maupun auto-sync**, namun menyediakan jaminan idempotency dan endpoint lookup pemulihan berbasis server.

---

## 1. Matriks Mutasi & Strategi Pemulihan

| Endpoint | `idempotency_key` | Concurrency / Guard | Lookup Recovery | Risiko & Aturan Retry |
|---|---|---|---|---|
| `POST /api/v1/admin/products/unified` | **Ya** (`idempotency_keys`) | Unique `item_code` | **Ya** (`admin.products.unified_create`) | Aman di-retry dengan **key & payload sama**. Jika produk terhapus permanen → `resource_deleted` (jangan replay). |
| `POST /api/v1/admin/inventory/initial-stock` | **Ya** (`stock_receipts`) | Product lock, `has_stock_history` | **Ya** (`inventory.initial_stock`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/inventory/restock` | **Ya** (`stock_receipts`) | Product lock, `expected_pieces_per_box` | **Ya** (`inventory.restock`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/inventory/operations/mark-unsellable`, `receive-unsellable`, `restore-sellable`, `write-off-unsellable` | **Ya** (`stock_operations`) | Product lock, saldo | **Ya** (`inventory.*`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/inventory/operations/adjust` | **Ya** (`stock_operations`) | `expected_version`, `expected_system_balance` | **Ya** (`inventory.adjust`) | Replay key dicek sebelum version/saldo sehingga retry aman. |
| `POST /api/v1/orders` | **Ya** (`idempotency_keys`) | Hold lock | **Ya** (`orders.create`) | Aman di-retry dengan key & payload sama. |
| `PUT /api/v1/orders/{id}/hold-line` | **Ya** (`idempotency_keys`) | `version` | **Ya** (`orders.hold_line`) | Replay dicek sebelum `version`. |
| `POST /api/v1/orders/{id}/hold/reacquire` | **Ya** (`idempotency_keys`) | `version` | **Ya** (`orders.hold_reacquire`) | Reacquire eksplisit; tidak pernah otomatis tanpa cek stok. |
| `POST /api/v1/orders/{id}/confirm` | **Ya** (`idempotency_keys`) | `version`, booking lock | **Ya** (`orders.confirm`) | Aman di-retry dengan key & payload sama. |
| `PATCH /api/v1/admin/orders/{id}` | **Ya** (`idempotency_keys`) | `version` | **Ya** (`orders.revise`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/orders/{id}/cancel` | **Ya** (`idempotency_keys`) | `version` | **Ya** (`orders.cancel`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/orders/{id}/finalize` | **Ya** (`idempotency_keys`) | `expected_version`, `preview_fingerprint` | **Ya** (`orders.finalize`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/sales/{id}/returns` | **Ya** (`idempotency_keys`) | `preview_fingerprint`, sale lock | **Ya** (`returns.create`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/returns/{id}/refund` | **Ya** (`idempotency_keys`) | `expected_version`, `unique(sales_return_id)` | **Ya** (`returns.refund`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/returns/{id}/inspect` | **Ya** (`idempotency_keys`) | `expected_version`, pending lock | **Ya** (`returns.inspect`) | Aman di-retry dengan key & payload sama. |
| `POST /api/v1/admin/products` (legacy) | Tidak | Unique `item_code` | Tidak | **No automatic retry.** Cek `GET /api/v1/products?search=` lebih dulu; disarankan pakai `/products/unified`. |
| `PATCH /api/v1/admin/products/{id}`, `/status`, `/cost` | Tidak | `version` wajib | Tidak | **No automatic retry.** Jika putus, baca `GET /api/v1/inventory/products/{id}` atau `/cost-history` dan muat ulang `version`. |
| `DELETE /api/v1/admin/products/{id}` | Tidak | `version` wajib, hard delete | Tidak | **No automatic retry.** Cek `GET /api/v1/inventory/products/{id}` sebelum bertindak. |
| `PATCH /api/v1/orders/{id}` | Tidak | `version` wajib | Tidak | **No automatic retry.** Muat ulang `GET /api/v1/orders/{id}` sebelum ubah ulang. |
| `POST /api/v1/orders/{id}/hold/heartbeat` | Tidak | `auth_version` + active hold | Tidak | Aman dipanggil ulang selama hold aktif; saat reconnect lakukan `GET /orders/{id}` dan `reacquire` bila expired. |
| `POST /api/v1/orders/{id}/hold/release` | Tidak | `hold_revision` | Tidak | Tidak melepas hold yang lebih baru. |
| `POST /api/v1/admin/customers`, `PATCH /customers/{id}`, `/status` | Tidak | `version` (untuk PATCH) | Tidak | **No automatic retry** (nama customer tidak unik; jangan menebak keberhasilan create lewat pencarian nama). Muat ulang daftar customer secara manual. |
| `POST /api/v1/admin/sales`, `PATCH /sales/{id}`, `/status`, `/reset-password` | Tidak | Unique `username` / admin auth | Tidak | **No automatic retry.** Khusus `reset-password` mencabut sesi aktif; cek daftar `GET /api/v1/admin/sales` secara manual. |
| `POST /api/v1/admin/sales/{id}/invoice-events` | Tidak | Admin audit append-only | Tidak | Tidak berefek keuangan/stok; tidak perlu auto-retry. |

---

## 2. Endpoint Recovery Lookup

```http
GET /api/v1/recovery/operations?operation={operation}&idempotency_key={key}
```
- **Auth & Rate Limit:** `auth:sanctum`, `auth.session_valid`, `throttle:recovery-lookup` (`20/menit` per `user_id|ip`).
- **Actor & Role Scope:** Hanya mencari milik actor yang sedang login (`actor_id` / `created_by`). Sales yang meminta operasi khusus admin (`inventory.*`, `admin.*`, `orders.finalize`, `returns.*`, `orders.revise`, `orders.cancel`) ditolak **`403 FORBIDDEN`**. Data modal/HPP tidak pernah dikirim ke `sales`.
- **Nilai `operation` yang didukung:**
  - Admin & Sales: `orders.create`, `orders.confirm`, `orders.hold_line`, `orders.hold_reacquire`
  - Khusus Admin: `admin.products.unified_create`, `inventory.initial_stock`, `inventory.restock`, `inventory.mark_unsellable`, `inventory.receive_unsellable`, `inventory.restore_sellable`, `inventory.write_off_unsellable`, `inventory.adjust`, `orders.revise`, `orders.cancel`, `orders.finalize`, `returns.create`, `returns.refund`, `returns.inspect`

### Status yang Dikembalikan (`data.recovery_status`)
Karena mutasi backend berjalan sinkron atomik dalam MySQL transaction (tidak ada background processing queue untuk penulisan stok/penjualan), backend hanya mengembalikan status yang dapat dibuktikan dari penyimpanan:

1. **`"succeeded"`** (`found: true`, `safe_to_retry_same_key: true`): operasi sebelumnya berhasil commit dalam jendela pemulihan. Field `resource_type`, `resource_id`, `recorded_at`, dan `resource` (disanitasi sesuai role) dikembalikan.
2. **`"resource_deleted"`** (`found: true`, `safe_to_retry_same_key: false`): key tercatat (mis. `admin.products.unified_create`), tetapi resource produk telah dihapus permanen oleh admin. Jangan replay key lama.
3. **`"expired"`** (`found: true`, `safe_to_retry_same_key: false`): key tercatat tetapi lebih tua dari `IDEMPOTENCY_RECOVERY_WINDOW_DAYS` (default **`30` hari** di [`config/idempotency.php`](../config/idempotency.php)). Catatan: tidak ada job penghapusan otomatis `idempotency_keys`, namun lookup menandai record di luar jendela pemulihan sebagai `expired` agar klien **tidak** melakukan retry buta.
4. **`"unknown"`** (`found: false`, `safe_to_assume_not_processed: false`): key tidak ditemukan untuk actor tersebut. **Kondisi ini TIDAK membuktikan permintaan belum diproses** (bisa saja putus sebelum sampai server, atau dicari dengan user berbeda).

*(Status `"processing"` dan `"failed_final"` tidak dipersistensikan karena kegagalan validasi/konflik selalu rollback bersih tanpa menulis `idempotency_keys`.)*

---

## 3. Aturan Wajib Frontend Saat Timeout / Reconnect

1. **Dilarang Membuat `idempotency_key` Baru Otomatis:** Ketika mutasi timeout atau `recovery_status == "unknown"`, **jangan** membuat key baru secara otomatis. Gunakan key & payload yang sama persis jika ingin mencoba ulang, atau periksa daftar data aktual.
2. **Hold & Expiry Saat Offline:** Offline tidak memperpanjang hold (otoritas tetap `expires_at` server). Saat online kembali, frontend wajib memuat ulang `GET /api/v1/orders/{id}`, `GET /api/v1/inventory/products`, serta `version` dan `hold_revision` terbaru. Bila hold sudah kedaluwarsa, panggil `POST /api/v1/orders/{id}/hold/reacquire` secara eksplisit (bukan menganggap hold lama masih hidup).
3. **Preview Stale:** Setelah reconnect, `finalize-preview` dan `returns/preview` harus dipanggil ulang agar `preview_fingerprint`, harga/modal, dan `version` tervalidasi terhadap data terbaru.
4. **Sesi Berubah:** Jika user logout/login dengan akun berbeda atau sesi digantikan (`401 SESSION_REPLACED` / `UNAUTHENTICATED`), hentikan antrean retry key milik sesi lama.
