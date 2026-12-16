# Catatan CLI Reset Data Operasional Kelvin Toys

Perintah ini memakai Artisan command [`app:reset-operational-data`](../app/Console/Commands/ResetOperationalData.php) untuk mengosongkan seluruh data transaksi/operasional sambil **mempertahankan `users`, sesi login (`sessions` & `personal_access_tokens`), `customers`, dan master `products` (dengan stok direset ke `0`)**.

---

## 1. Cek Dulu (Dry-Run — Aman, Tidak Mengubah Data)

```sh
php artisan app:reset-operational-data --keep-customers
```

---

## 2. Eksekusi Instan (Database `kelvin_toys`)

```sh
php artisan app:reset-operational-data --execute --keep-customers --confirm-database=kelvin_toys
```

### Yang Dipertahankan
- `users` (akun admin & sales)
- `sessions` (sesi login Web)
- `personal_access_tokens` (token login Android)
- `customers` (master customer langganan, karena memakai `--keep-customers`)
- `products` (record barang tetap ada, namun `sellable_stock`, `reserved_stock`, `unsellable_stock`, `return_pending_inspection_stock`, dan `has_stock_history` direset ke `0`, `latest_cost_piece` direset ke `NULL`, serta `inventory_revision` dinaikkan)

### Yang Dikosongkan (`TRUNCATE`)
- Pesanan & booking: `orders`, `order_items`, `stock_holds`, `stock_reservations`
- Penjualan & pembayaran: `sales`, `sale_items`, `sale_payments`
- Retur, refund, & inspeksi: `sales_returns`, `sales_return_items`, `sales_return_refunds`, `sales_return_inspections`, `sales_return_inspection_items`
- Stok & modal historis: `stock_receipts`, `stock_receipt_items`, `stock_movements`, `stock_operations`, `product_cost_histories`
- Lainnya: `idempotency_keys`, `audit_logs`

---

## 3. Opsi Tambahan & Verifikasi Setelah Reset

- Jika ingin **modal (`latest_cost_piece`) tetap dipertahankan** dan hanya stok yang `0`, tambahkan `--keep-cost`:
  ```sh
  php artisan app:reset-operational-data --execute --keep-customers --keep-cost --confirm-database=kelvin_toys
  ```
- Verifikasi konsistensi setelah reset:
  ```sh
  php artisan app:audit-inventory-invariants
  ```
- **Pengaman:** Perintah ini otomatis ditolak jika `APP_ENV=production`.
