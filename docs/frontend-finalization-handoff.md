# Frontend Sales Finalization Handoff — Kelvin Toys (Flutter Web & Flutter Android)

Dokumen ini adalah panduan mandiri (*self-contained*) untuk modul **Tahap 5B: Review Administrator, Diskon per Baris, Pembayaran Lunas, dan Finalisasi Penjualan** berdasarkan implementasi aktual backend Laravel.

> **Batasan Tahap 5B:**
> - **Belum tersedia:** Print invoice, retur/refund, pembatalan transaksi final, laporan laba UI, payment gateway (QRIS/kartu otomatis), dan penghapusan otomatis 3 bulan.
> - **Penjualan Final Immutable:** Setelah pesanan berstatus `"finalized"`, transaksi penjualan **tidak dapat diedit, direvisi, atau dibatalkan** melalui endpoint order/master (koreksi akan ditangani modul retur pada tahap berikutnya).

---

## 1. Daftar Endpoint Tahap 5B

| Method | Endpoint | Akses | Keterangan |
| --- | --- | --- | --- |
| `POST` | `/api/v1/admin/orders/{id}/finalize-preview` | `administrator` | Preview finalisasi (tidak mengubah stok) + `preview_fingerprint` |
| `POST` | `/api/v1/admin/orders/{id}/finalize` | `administrator` | Submit finalisasi atomik (wajib `idempotency_key`, `expected_version`, `preview_fingerprint`) |
| `GET` | `/api/v1/sales` | `administrator`, `sales` | Daftar penjualan paginated (`sales` hanya melihat miliknya, tanpa modal/profit) |
| `GET` | `/api/v1/sales/{id}` | `administrator`, `sales` | Detail penjualan + items (`sales` ditolak `403` untuk milik sales lain, tanpa modal/profit) |

---

## 2. Preview Finalisasi (`POST /api/v1/admin/orders/{id}/finalize-preview`)

- Hanya untuk pesanan berstatus `"confirmed"`.
- Mengembalikan harga jual snapshot pesanan (tidak ditimpa harga jual master terbaru), modal acuan terbaru (`latest_cost_piece`), HPP baris (`line_cost_total`), peringatan below-cost, dan **`preview_fingerprint`**.

### Request Body (Opsional `discounts`)
```json
{
  "discounts": [
    {
      "order_item_id": 12,
      "discount_amount": "5000.00"
    }
  ]
}
```

### Respons (`200 OK`)
```json
{
  "success": true,
  "data": {
    "preview": {
      "order_id": 5,
      "order_number": "ORD-20261214154500-AB12CD",
      "status": "confirmed",
      "version": 2,
      "owner": { "id": 2, "name": "Sales Satu", "username": "sales1" },
      "customer_id": 1,
      "customer_type": "master",
      "customer_name_snapshot": "Toko Ceria",
      "preview_fingerprint": "64-char-sha256-hex...",
      "items": [
        {
          "order_item_id": 12,
          "product_id": 10,
          "item_code_snapshot": "KT-FIN-01",
          "product_name_snapshot": "Mainan Finalisasi",
          "input_quantity": 6,
          "input_unit": "pcs",
          "snapshot_pieces_per_box": 10,
          "total_pieces": 6,
          "unit_price_snapshot": "10000.00",
          "gross_line_amount": "60000.00",
          "discount_amount": "5000.00",
          "net_line_amount": "55000.00",
          "latest_cost_piece": "6000.00",
          "line_cost_total": "36000.00",
          "line_gross_profit": "19000.00",
          "below_cost": false
        }
      ],
      "totals": {
        "gross_total": "60000.00",
        "discount_total": "5000.00",
        "net_total": "55000.00",
        "cost_total": "36000.00",
        "gross_profit": "19000.00"
      },
      "warnings": {
        "unset_cost_items": [],
        "below_cost_items": []
      }
    }
  }
}
```
> **Penting:** Jika `latest_cost_piece` pada produk atau `version` pesanan berubah setelah preview, submit finalisasi akan menolak dengan **`409 FINALIZE_PREVIEW_STALE`** beserta `error.details.latest_preview`. UI wajib meninjau ulang `latest_preview` sebelum submit ulang.

---

## 3. Diskon Nominal per Baris & Batasan

- Diskon adalah **nominal rupiah per baris item** (`discount_amount`), bukan per pcs dan bukan persentase/header.
- Batasan: `0.00 <= discount_amount <= gross_line_amount` (`422 INVALID_DISCOUNT` jika di luar batas).
- `net_line_amount = gross_line_amount - discount_amount`.
- `net_total` (total payable) **harus `> 0.00`** (`422 ZERO_PAYABLE_NOT_ALLOWED` jika `0.00`).
- Jika `net_line_amount < line_cost_total`, wajib konfirmasi **`acknowledge_below_cost: true`** (`422 BELOW_COST_CONFIRMATION_REQUIRED` jika belum disetujui).
- Jika ada item dengan `latest_cost_piece == null`, finalisasi ditolak **`422 COST_NOT_SET`** (`latest_cost_piece = "0.00"` tetap valid).

---

## 4. Rumus Pembayaran Lunas

Semua transaksi wajib lunas (`cash`, `transfer`, atau `mixed`). Backend menghitung `cash_applied`, `change_amount`, dan `payment_method` sendiri:
- `0.00 <= transfer_amount <= net_total`
- `cash_applied = net_total - transfer_amount`
- Jika `cash_applied == 0.00` (**Full Transfer**, `payment_method = "transfer"`):
  - `cash_tendered` **wajib `"0.00"`** (`422 INVALID_PAYMENT` jika bukan nol).
  - `change_amount = "0.00"`.
- Jika `cash_applied > 0.00` (**Cash** jika `transfer_amount == 0.00`, atau **Mixed** jika `transfer_amount > 0.00`):
  - `cash_tendered >= cash_applied` (`422 INSUFFICIENT_PAYMENT` jika kurang).
  - `change_amount = cash_tendered - cash_applied`.

### Request Body Submit Finalisasi (`POST /api/v1/admin/orders/{id}/finalize`)
```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440501",
  "expected_version": 2,
  "preview_fingerprint": "64-char-sha256-hex...",
  "discounts": [
    {
      "order_item_id": 12,
      "discount_amount": "5000.00"
    }
  ],
  "acknowledge_below_cost": false,
  "payment": {
    "transfer_amount": "15000.00",
    "cash_tendered": "50000.00",
    "transfer_reference": "BCA-REF-8821"
  },
  "notes": "Lunas di kasir"
}
```

---

## 5. Respons Role-Based (`administrator` vs `sales`) & Recovery Timeout

### 5.1 Respons `administrator` (`201 Created` / Replay `200 OK`)
Menyertakan `cost_total`, `gross_profit`, serta `unit_cost_snapshot`, `line_cost_total`, dan `line_gross_profit` pada setiap item, plus `sales_owner` (sales asal) dan `finalized_by` (admin pemroses) secara terpisah.

### 5.2 Respons `sales` (`GET /api/v1/sales` & `GET /api/v1/sales/{id}`)
`sales` hanya melihat penjualan miliknya (`sales_owner_id == user.id`), dan response **tidak** mengandung `cost_total`, `gross_profit`, `unit_cost_snapshot`, `line_cost_total`, maupun `line_gross_profit`:
```json
{
  "success": true,
  "data": {
    "sale": {
      "id": 1,
      "sale_number": "SL-20261214155000-XY12AB",
      "order_id": 5,
      "sales_owner": { "id": 2, "name": "Sales Satu", "username": "sales1" },
      "finalized_by": { "id": 1, "name": "Admin Utama", "username": "admin_kelvin" },
      "customer_id": 1,
      "customer_type": "master",
      "customer_name_snapshot": "Toko Ceria",
      "gross_total": "60000.00",
      "discount_total": "5000.00",
      "net_total": "55000.00",
      "payment": {
        "payment_method": "mixed",
        "transfer_amount": "15000.00",
        "cash_tendered": "50000.00",
        "cash_applied": "40000.00",
        "change_amount": "10000.00",
        "transfer_reference": "BCA-REF-8821",
        "paid_at": "2026-12-14T15:50:00+00:00"
      },
      "items": ["...tanpa unit_cost_snapshot / line_cost_total / line_gross_profit..."]
    }
  }
}
```

### 5.3 Pemulihan Setelah Timeout (`idempotency_key` & Lookup Order)
1. Ulangi `POST /api/v1/admin/orders/{id}/finalize` dengan `idempotency_key` dan payload yang sama -> server mengembalikan `200 OK` (`idempotent_replay: true`) dengan hasil penjualan yang sama.
2. Atau panggil `GET /api/v1/orders/{id}`: jika `status == "finalized"`, field `data.order.sale_id` berisi ID penjualan final yang dapat langsung diambil lewat `GET /api/v1/sales/{sale_id}`.

---

## 6. Perubahan Kontrak Orders & Inventory
- `orders.status` kini mendukung nilai keempat: **`"finalized"`** (`GET /api/v1/orders/{id}` menyertakan `sale_id`).
- Endpoint `PATCH /api/v1/admin/orders/{id}` dan `POST /api/v1/admin/orders/{id}/cancel` menolak order `"finalized"` dengan `422 INVALID_ORDER_STATUS`.
- `GET /api/v1/admin/inventory/movements` kini mendukung `movement_type=sale` (`quantity_delta` negatif).
