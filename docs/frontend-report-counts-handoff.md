# Frontend Handoff: Kontrak Jumlah Transaksi & Dokumen Retur Laporan

Dokumen ini menjelaskan path JSON aktual untuk jumlah transaksi penjualan dan dokumen retur pada endpoint laporan Kelvin Toys. **Tidak ada perubahan source backend** karena field sudah tersedia dengan nama kanonik `sale_count` dan `return_document_count` (bukan `sales_count` atau `return_count`).

---

## 1. Endpoint & Query Parameters

- `GET /api/v1/admin/reports/summary`
- `GET /api/v1/admin/reports/trends`

Query parameter:
- `date_from` (opsional, `YYYY-MM-DD`, default tanggal 1 bulan berjalan di `Asia/Jakarta`)
- `date_to` (opsional, `YYYY-MM-DD`, default hari ini di `Asia/Jakarta`)
- `sales_id` (opsional, integer ID sales pemilik penjualan asal)
- `grouping` (khusus `trends`: `"day"` atau `"month"`, default `"day"`)

---

## 2. Path JSON Pasti & Tipe Data

Semua nilai count bertipe **JSON integer** non-negatif (`0` pada periode kosong):

| Informasi | Path di `summary` | Path di `trends` (per item) | Tipe |
|---|---|---|---|
| Jumlah penjualan final | `data.profit_summary.sale_count` | `data.items[].sale_count` | `int` |
| Jumlah dokumen retur posted | `data.profit_summary.return_document_count` | `data.items[].return_document_count` | `int` |
| Jumlah pcs terjual | `data.profit_summary.pcs_sold` | `data.items[].pcs_sold` | `int` |
| Jumlah pcs diretur | `data.profit_summary.pcs_returned` | `data.items[].pcs_returned` | `int` |

---

## 3. Definisi Count

- **`sale_count`**: jumlah dokumen penjualan final (`sales`) pada rentang `finalized_at` lokal bisnis (`[start_inclusive, end_exclusive)`). Satu penjualan dengan banyak item atau banyak pembayaran tetap dihitung `1`. Draft, hold, dan order `confirmed` belum final tidak dihitung. Transaksi yang diretur penuh tetap dihitung sebagai transaksi penjualan historis.
- **`return_document_count`**: jumlah dokumen retur berstatus `posted` (`sales_returns`) pada rentang `posted_at` lokal bisnis. Satu retur dengan banyak item tetap dihitung `1`. Settlement refund dan pemeriksaan kondisi barang (`inspect`) tidak menambah `return_document_count`.
- **`pcs_sold`** & **`pcs_returned`**: jumlah total integer pcs terjual (`sale_items.total_pieces`) dan diretur (`sales_returns.total_returned_pieces`).

---

## 4. Contoh JSON Terverifikasi

### A. `GET /api/v1/admin/reports/summary?date_from=2026-12-14&date_to=2026-12-15`
```json
{
  "success": true,
  "data": {
    "metadata": {
      "date_from": "2026-12-14",
      "date_to": "2026-12-15",
      "business_timezone": "Asia/Jakarta",
      "sales_id": null,
      "generated_at": "2026-12-15T16:56:00+07:00"
    },
    "profit_summary": {
      "gross_sales_before_discount": "108000.00",
      "sales_discount": "0.00",
      "sales_after_discount": "108000.00",
      "posted_return_value": "22000.00",
      "net_sales": "86000.00",
      "sales_cogs": "64000.00",
      "return_cogs_reversal": "13000.00",
      "net_cogs": "51000.00",
      "gross_profit": "35000.00",
      "gross_margin_percent": "40.70",
      "sale_count": 2,
      "return_document_count": 1,
      "pcs_sold": 10,
      "pcs_returned": 2
    }
  }
}
```

### B. Satu Item `GET /api/v1/admin/reports/trends?date_from=2026-12-14&date_to=2026-12-15&grouping=day`
```json
{
  "period": "2026-12-14",
  "gross_sales_before_discount": "108000.00",
  "sales_discount": "0.00",
  "sales_after_discount": "108000.00",
  "posted_return_value": "0.00",
  "net_sales": "108000.00",
  "sales_cogs": "64000.00",
  "return_cogs_reversal": "0.00",
  "net_cogs": "64000.00",
  "gross_profit": "44000.00",
  "gross_margin_percent": "40.74",
  "sale_count": 2,
  "return_document_count": 0,
  "pcs_sold": 10,
  "pcs_returned": 0,
  "cash_received_applied": "108000.00",
  "transfer_received": "0.00",
  "cash_refunded": "0.00",
  "transfer_refunded": "0.00",
  "net_cash_movement": "108000.00",
  "net_transfer_movement": "0.00"
}
```
