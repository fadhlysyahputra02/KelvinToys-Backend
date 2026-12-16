# Frontend Handoff: Invoice Data & Activity Audit (Tahap 6A)

Dokumen ini merupakan kontrak aktual backend Laravel Kelvin Toys untuk pengambilan data invoice penjualan final dan pencatatan aktivitas invoice oleh frontend Flutter (Web & Android).

---

## 1. Ringkasan Aturan & Batasan

1. **Hanya Penjualan Final:** Invoice hanya tersedia untuk pesanan yang sudah difinalisasi (`status = finalized` / record `sales` sudah ada). Pesanan `draft`, `confirmed`, atau `cancelled` ditolak dengan `422 ORDER_NOT_FINALIZED`.
2. **Hanya Administrator:** Endpoint invoice dan audit aktivitas invoice hanya boleh diakses oleh role `administrator` (`403 FORBIDDEN` untuk `sales`). Sales tetap memiliki akses ke `GET /api/v1/sales` dan `GET /api/v1/sales/{id}` sesuai kontrak Tahap 5B, bukan endpoint invoice admin.
3. **Tanpa Nomor SI:** Backend tidak mengembalikan atau menampilkan nomor SI (`si_number`). Referensi sistem menggunakan `transaction_id`, `transaction_reference`, dan `order_id`.
4. **Tanpa Data Sensitif / Modal / Profit:** Payload invoice telah difilter oleh backend dan **tidak pernah** menyertakan modal (`latest_cost_piece`, `unit_cost_snapshot`, `cost_total`, `line_cost_total`), laba (`gross_profit`, `line_gross_profit`), token, atau data internal sensitif.
5. **Seluruh Nilai Uang Berupa Decimal String:** Semua nominal uang dikirim sebagai string desimal 2 angka di belakang koma (contoh: `"160000.00"`), tanpa perhitungan float.
6. **Tanpa Pagination Pemotongan Item:** Seluruh baris item penjualan (`sale_items`) dikembalikan sekaligus dalam satu respons, terurut deterministik berdasarkan `id` (`line_number` 1..N). Aturan **maksimal 15 baris per halaman cetak** diimplementasikan pada renderer PDF Flutter.
7. **Read-Only & Idempoten:** Membaca endpoint invoice berulang kali tidak mengubah stok, pembayaran, maupun tanggal transaksi (`transaction_at` selalu tanggal finalisasi `finalized_at`, bukan tanggal cetak).

---

## 2. Konfigurasi Identitas Toko & Timezone

Identitas toko dan timezone tampilan dikonfigurasi secara terpusat di `config/invoice.php` melalui `.env`:

| Env Key | Default | Tipe | Keterangan |
|---|---|---|---|
| `STORE_NAME` | `"Kelvin Toys"` | `string` | Nama toko pada header invoice |
| `STORE_ADDRESS` | `null` | `string \| null` | Alamat toko opsional (null jika belum diatur) |
| `STORE_PHONE` | `null` | `string \| null` | Telepon toko opsional (null jika belum diatur) |
| `INVOICE_DISPLAY_TIMEZONE` | `"Asia/Jakarta"` | `string` | Timezone tampilan untuk `transaction_at` dan `paid_at` |

- `transaction_at` dan `paid_at` dikirim dalam format ISO-8601 timezone-aware sesuai `display_timezone` (contoh: `2026-12-15T10:15:30+07:00`).
- `transaction_at_utc` juga disediakan dalam UTC (`2026-12-15T03:15:30+00:00`).

---

## 3. Endpoint Invoice Admin

Semua endpoint berada di bawah autentikasi Sanctum (`auth:sanctum`, `auth.session_valid`), role `administrator`, dan rate-limiter `throttle:admin-sensitive`. Tidak ada public URL tanpa otorisasi.

### A. Ambil Data Invoice berdasarkan Sale ID
```http
GET /api/v1/admin/sales/{id}/invoice
```

### B. Ambil Data Invoice berdasarkan Order ID
```http
GET /api/v1/admin/orders/{id}/invoice
```
- Jika order ditemukan tetapi belum berstatus `finalized`, backend mengembalikan `422 ORDER_NOT_FINALIZED`.
- Jika order atau sale tidak ditemukan, backend mengembalikan `404 ORDER_NOT_FOUND` atau `404 SALE_NOT_FOUND`.

### Contoh Respons Sukses (`200 OK`)

```json
{
  "success": true,
  "data": {
    "store": {
      "name": "Kelvin Toys",
      "address": null,
      "phone": null
    },
    "transaction_id": 12,
    "transaction_reference": "SL-20261215101530-AB12CD",
    "order_id": 45,
    "transaction_at": "2026-12-15T10:15:30+07:00",
    "transaction_at_utc": "2026-12-15T03:15:30+00:00",
    "display_timezone": "Asia/Jakarta",
    "customer_name": "Toko Bintang",
    "customer_type": "master",
    "sales_name": "Budi Sales",
    "sales_name_is_snapshot": true,
    "items": [
      {
        "line_number": 1,
        "item_code": "KT-A01",
        "name": "Mobil Remote",
        "quantity": 2,
        "unit": "box",
        "pieces_per_box": 6,
        "total_pieces": 12,
        "unit_price": "84000.00",
        "gross_line_amount": "168000.00",
        "discount_amount": "8000.00",
        "net_line_amount": "160000.00"
      }
    ],
    "item_count": 1,
    "totals": {
      "subtotal_before_discount": "168000.00",
      "discount_total": "8000.00",
      "net_total": "160000.00",
      "payment_method": "cash",
      "cash_applied": "160000.00",
      "transfer_amount": "0.00",
      "cash_tendered": "200000.00",
      "change_amount": "40000.00",
      "transfer_reference": null,
      "paid_at": "2026-12-15T10:15:30+07:00"
    }
  }
}
```

### Kamus Field

| Field | Tipe | Nullable | Keterangan |
|---|---|---|---|
| `store.name` | `string` | Tidak | Nama toko (`Kelvin Toys`) |
| `store.address` | `string` | Ya | Alamat toko dari konfigurasi |
| `store.phone` | `string` | Ya | Telepon toko dari konfigurasi |
| `transaction_id` | `int` | Tidak | ID internal tabel `sales` |
| `transaction_reference` | `string` | Tidak | Kode referensi internal (`SL-...`), bukan nomor SI |
| `order_id` | `int` | Tidak | ID order asal |
| `transaction_at` | `string` | Ya | Waktu finalisasi dalam `display_timezone` (ISO-8601) |
| `transaction_at_utc` | `string` | Ya | Waktu finalisasi dalam UTC (ISO-8601) |
| `display_timezone` | `string` | Tidak | Zona waktu tampilan |
| `customer_name` | `string` | Tidak | Snapshot nama customer saat transaksi |
| `customer_type` | `string` | Tidak | `master` atau `manual` |
| `sales_name` | `string` | Ya | Snapshot nama sales (`sales_owner_name_snapshot`) |
| `sales_name_is_snapshot` | `boolean` | Tidak | `true` jika berasal dari kolom snapshot, `false` jika fallback data lama |
| `items[].line_number` | `int` | Tidak | Nomor urut baris mulai dari 1 |
| `items[].item_code` | `string` | Tidak | Snapshot kode barang |
| `items[].name` | `string` | Tidak | Snapshot nama barang |
| `items[].quantity` | `int` | Tidak | Jumlah input dalam satuan transaksi |
| `items[].unit` | `string` | Tidak | `pcs` atau `box` |
| `items[].pieces_per_box` | `int` | Tidak | Snapshot isi per dus |
| `items[].total_pieces` | `int` | Tidak | Total pcs baris (`quantity * pieces_per_box` jika `box`) |
| `items[].unit_price` | `string` (decimal) | Tidak | Snapshot harga jual per `unit` |
| `items[].gross_line_amount` | `string` (decimal) | Tidak | Total kotor baris sebelum diskon |
| `items[].discount_amount` | `string` (decimal) | Tidak | Diskon nominal baris |
| `items[].net_line_amount` | `string` (decimal) | Tidak | Total bersih baris (`gross_line_amount - discount_amount`) |
| `item_count` | `int` | Tidak | Jumlah total baris item |
| `totals.subtotal_before_discount` | `string` (decimal) | Tidak | Total kotor seluruh baris |
| `totals.discount_total` | `string` (decimal) | Tidak | Total diskon seluruh baris |
| `totals.net_total` | `string` (decimal) | Tidak | Tagihan bersih akhir |
| `totals.payment_method` | `string` | Tidak | `cash`, `transfer`, atau `mixed` |
| `totals.cash_applied` | `string` (decimal) | Tidak | Bagian tunai yang melunasi tagihan |
| `totals.transfer_amount` | `string` (decimal) | Tidak | Nominal transfer |
| `totals.cash_tendered` | `string` (decimal) | Tidak | Uang tunai yang diserahkan |
| `totals.change_amount` | `string` (decimal) | Tidak | Kembalian tunai |
| `totals.transfer_reference` | `string` | Ya | Referensi transfer manual |
| `totals.paid_at` | `string` | Ya | Waktu pembayaran dalam `display_timezone` (ISO-8601) |

### Catatan Keterbatasan Snapshot Data Lama
- Kolom `sales.sales_owner_name_snapshot` ditambahkan pada Tahap 6A untuk mengunci nama sales pada saat finalisasi.
- Untuk transaksi penjualan yang difinalisasi **sebelum** migrasi Tahap 6A dijalankan, `sales_owner_name_snapshot` bernilai `null`. Backend melakukan fallback membaca relasi `salesOwner.name` saat ini dan menandai `sales_name_is_snapshot: false`, tanpa mengarang nilai historis yang tidak tercatat.

---

## 4. Endpoint Audit Aktivitas Invoice

Backend membedakan antara pembacaan data invoice (`invoice.accessed`, dicatat otomatis saat `GET .../invoice` dipanggil) dan niat aksi cetak/unduh oleh admin:

```http
POST /api/v1/admin/sales/{id}/invoice-events
```

### Request Body
```json
{
  "action": "print_requested",
  "channel": "pdf"
}
```
- `action` (wajib): hanya menerima `"print_requested"` atau `"download_requested"`. Nilai lain ditolak dengan `422 VALIDATION_ERROR`.
- `channel` (opsional, nullable): `"pdf"`, `"browser"`, atau `"thermal"`.

### Contoh Respons Sukses (`201 Created`)
```json
{
  "success": true,
  "data": {
    "sale_id": 12,
    "action": "print_requested",
    "channel": "pdf",
    "audit_recorded": true,
    "recorded_at": "2026-12-15T10:16:05+07:00"
  }
}
```
- Audit dicatat dengan `physical_print_confirmed: false` karena aplikasi tidak dapat memverifikasi kertas benar-benar keluar dari printer.
- Kegagalan pencatatan audit tidak akan membatalkan respons baca atau memicu pemrosesan ulang transaksi penjualan.

---

## 5. Error Contracts

| HTTP | `error.code` | Kapan Terjadi |
|---|---|---|
| `401` | `UNAUTHENTICATED` | Belum login / token atau sesi tidak valid |
| `403` | `FORBIDDEN` | User bukan `administrator` (misalnya `sales`) |
| `404` | `SALE_NOT_FOUND` | `sale_id` tidak ditemukan |
| `404` | `ORDER_NOT_FOUND` | `order_id` tidak ditemukan |
| `422` | `ORDER_NOT_FINALIZED` | Order ada, tetapi status masih `draft`, `confirmed`, atau `cancelled` |
| `422` | `VALIDATION_ERROR` | Payload `invoice-events` tidak valid (`action` di luar whitelist) |
