# Handoff Frontend: Gudang Luar + Hard Delete Barang

Backend branch `feature/gudang-luar`. Semua endpoint di bawah prefix
`/api/v1`, format response sama seperti endpoint lain
(`{success, data}` / `{success:false, error:{code,message,details}}`).

## Konsep

- Satu admin utama = satu store. Di dalam store ada satu lokasi stok
  bawaan `type:"store"` (label **Stock Gudang Store**) dan nol/lebih
  gudang luar `type:"external"` (label **Stock Gudang Luar {nama}**).
- Barang yang sama bisa punya stok terpisah per lokasi. Total stok
  agregat lama (`sellable_stock`, `reserved_stock`, `available_stock`)
  tetap total semua lokasi.
- Role baru **`admin_gudang`**: terikat satu gudang luar, hanya
  tambah/hapus/edit qty stok gudang itu + checklist gudang itu.
  Tidak ada harga jual/modal di response-nya. Role `warehouse` lama
  tetap menangani lokasi store saja.
- Order sales dialokasikan otomatis **store dulu, lalu gudang luar
  urut dibuat**. Contoh stok store 12 + luar 20, order 24 →
  alokasi 12 store + 12 luar. Struk konsumen tetap satu baris agregat;
  checklist gudang terpisah per lokasi ambil.

## Lokasi stok (admin utama)

```
GET    /admin/stock-locations
POST   /admin/stock-locations            {name, is_active?}
PATCH  /admin/stock-locations/{id}       {name?, is_active?}
DELETE /admin/stock-locations/{id}
```

Item: `{id, store_id, type, name, label, is_active,
total_quantity_pieces, total_reserved_pieces, product_count,
active_user_count, created_at, updated_at}`.

- POST selalu membuat gudang luar (`type` boleh dikirim hanya
  `"external"`). Nama `"Store"` dan nama duplikat ditolak 422.
- Lokasi store tidak bisa dihapus/dinonaktifkan (422).
- DELETE gudang luar hanya bila stoknya kosong, tidak ada akun
  admin_gudang aktif, dan belum ada riwayat alokasi/checklist;
  selain itu 422 dengan pesan jelas (nonaktifkan saja).
- Gudang luar nonaktif tidak ikut alokasi order baru.

## Akun admin_gudang (admin utama)

Lewat endpoint akun gudang yang sudah ada:

```
GET    /admin/warehouse-users?role=admin_gudang&stock_location_id={id}
POST   /admin/warehouse-users   {name, username, password,
                                 role:"admin_gudang", stock_location_id}
PATCH  /admin/warehouse-users/{id}  {name?, role?, stock_location_id?}
PATCH  /admin/warehouse-users/{id}/status
POST   /admin/warehouse-users/{id}/reset-password
DELETE /admin/warehouse-users/{id}
```

- `stock_location_id` wajib untuk `admin_gudang` dan harus gudang
  luar aktif milik store admin yang mengelola (422
  `STOCK_LOCATION_REQUIRED` / `STOCK_LOCATION_INVALID`).
- Tanpa `role:"admin_gudang"` akun tetap role `warehouse` biasa.
- Payload user kini menyertakan `stock_location_id` dan
  `stock_location` (objek lokasi atau null), termasuk di
  `GET /auth/me`. Login admin_gudang sama seperti gudang (satu
  perangkat).
- Mengubah role/ikatan gudang mencabut sesi aktif akun itu.

## Akun karyawan multi-akses (admin utama)

Satu akun karyawan boleh memegang kombinasi akses `sales`,
`warehouse` (gudang lama/lokasi store), dan `admin_gudang` (gudang
luar) sekaligus. Payload user di semua endpoint (termasuk
`GET /auth/me` dan response login) kini menyertakan:

- `accesses`: array string subset `["sales","warehouse","admin_gudang"]`
  urut kanonis itu (administrator: `[]`).
- `role`: role utama untuk kompatibilitas aplikasi lama, prioritas
  `sales` > `warehouse` > `admin_gudang`.
- `stock_location_id` / `stock_location`: hanya terisi bila akses
  `admin_gudang` ikut; selain itu `null`.

Kelola lewat endpoint baru (admin utama, store sendiri saja):

```
GET    /admin/employees?search=&is_active=&access=&stock_location_id=&per_page=
POST   /admin/employees   {name, username, password, accesses:[...], stock_location_id?}
PATCH  /admin/employees/{id}  {name?, username?, accesses?, stock_location_id?, is_active?}
POST   /admin/employees/{id}/reset-password  {password}
DELETE /admin/employees/{id}
```

- `accesses` wajib minimal satu. `admin_gudang` dicentang wajib
  `stock_location_id` gudang luar aktif milik store sendiri
  (422 `STOCK_LOCATION_REQUIRED` / `STOCK_LOCATION_INVALID`); tanpa
  `admin_gudang`, `stock_location_id` diabaikan dan disimpan `null`.
- Daftar `data.items` + `data.pagination` sama seperti endpoint user
  lama. DELETE mengikuti pola lama: berriwayat (dari akses mana pun)
  hanya dinonaktifkan + sesi dicabut (`data.result:"deactivated"`),
  tanpa riwayat dihapus permanen (`data.result:"deleted"`).
- Otorisasi per akses: sales+warehouse bisa endpoint sales (dengan
  harga) dan gudang (qty saja); sales+admin_gudang bisa sales dan
  stok gudang luarnya saja (qty saja, tanpa harga di endpoint
  admin-gudang); warehouse saja tetap tanpa harga; admin_gudang saja
  hanya gudangnya. Checklist warehouse+admin_gudang melihat dua
  kelompok lokasi; complete/reopen akun dua lokasi gudang wajib
  mengirim `stock_location_id` kelompoknya.
- Mengubah/mencabut akses TIDAK mencabut sesi: request berikutnya ke
  endpoint akses yang dicabut langsung `403`, akses lain tetap
  jalan. Frontend muat ulang `GET /auth/me` agar menu mengikuti
  `accesses` terbaru. Menonaktifkan/reset password/hapus tetap
  mencabut seluruh sesi. Login karyawan tetap terkunci satu
  perangkat.
- Endpoint lama `admin/sales` dan `admin/warehouse-users` tetap
  jalan dan kini juga mengenali akun multi-akses yang memegang akses
  terkait (mengubah role gudang di jalur lama mempertahankan akses
  sales-nya).

## Stok gudang luar (admin_gudang)

```
GET    /admin-gudang/products?search=&has_stock=1&per_page=
GET    /admin-gudang/products/{productId}
POST   /admin-gudang/products            {product_id, quantity_pieces, reason?}
PATCH  /admin-gudang/products/{productId} {quantity_pieces, reason?}
DELETE /admin-gudang/products/{productId}
```

- Response menyertakan `stock_location` (gudangnya) dan item qty
  lokasi itu saja: `quantity_pieces`, `reserved_pieces`,
  `held_pieces`, `available_pieces`, `in_stock_location`, plus field
  qty lama `sellable_stock`/`available_stock` yang kini berarti qty
  lokasi tersebut. Tanpa harga/modal.
- Setiap item juga memuat `store_available_pieces`: stok tersedia
  store (fisik store − reservasi pesanan confirmed − hold draft di
  store), yaitu batas selisih yang boleh dipindahkan ke gudang
  luar. Field ini ada di daftar katalog/picker (tanpa `has_stock`,
  termasuk barang yang belum ada di gudang luar — untuk dialog
  Tambah Barang), daftar `has_stock=1`, detail
  `GET /admin-gudang/products/{id}`, dan `data.product` response
  POST/PATCH (nilai sesudah pindahan). Dialog pindahan menampilkan
  stok store tersedia dari field ini dan perkiraan sisa =
  `store_available_pieces` − selisih qty yang diminta; jangan
  menghitung dari qty gudang luar atau total agregat. Rincian
  lokasi lain tetap tidak dibuka (`stock_locations` hanya entry
  gudang luar sendiri).
- POST menambahkan barang katalog yang belum ada di gudang itu
  (422 `PRODUCT_ALREADY_IN_STOCK_LOCATION` bila sudah ada; pakai
  PATCH). PATCH mengeset qty absolut naik/tetap. DELETE membuang
  baris stok kosong lokasi itu.
- **Semantiknya pindahan dari store, bukan stok baru:** POST qty N
  dan PATCH naik mengambil selisih dari stok tersedia store (fisik
  − reservasi − hold; store 300 + tambah 5 → store 295, gudang luar
  +5, total tetap 300). Selisih melebihi tersedia store ditolak
  422 `INSUFFICIENT_AVAILABLE_STOCK` (detail
  `available_pieces`/`requested_pieces`/dll.) — tampilkan pesan
  bahwa stok store tidak cukup, jangan tawarkan tambah stok baru.
  PATCH turun dan DELETE baris ber-qty **ditolak 422
  `WAREHOUSE_TRANSFER_APPROVAL_REQUIRED`** (detail
  `requested_pieces` = selisih/qty penuh, `quantity_before/after`,
  `transfer_request_endpoint`) tanpa menggerakkan stok: keduanya
  harus menjadi pengajuan pindah ke store yang disetujui admin
  utama (frontend mengarahkan edit turun sebesar selisih dan
  hapus baris sebesar qty penuh ke pengajuan itu, bukan memanggil
  endpoint ini; bila tetap terpanggil/menabrak perubahan qty di
  server, tampilkan pesan penolakannya apa adanya). DELETE
  langsung hanya baris kosong qty 0. Response POST/PATCH
  menyertakan `quantity_before/after`,
  `store_quantity_before/after`, `transfer_id`; DELETE baris
  kosong menyertakan `removed_quantity_pieces: 0`,
  `returned_to_store_quantity_pieces: 0` +
  `store_quantity_before/after` (sama) + `transfer_id: null`.
  Riwayatnya muncul sebagai **satu event**
  `type: transfer` berlabel `Transfer stok` (pasangan ledger
  `transfer_out`/`transfer_in` digabung; lihat kontrak event
  riwayat di `docs/api-contract.md`).
- Qty tidak boleh di bawah reservasi + hold aktif di lokasi itu
  (422 `STOCK_LOCATION_QTY_BELOW_BOOKED`). Field harga/nama/kode
  ditolak 422 (prohibited).

## Produk admin/sales: rincian lokasi

`GET /products`, `GET /products/{id}`, `GET /inventory/products`,
`GET /inventory/products/{id}` kini menyertakan:

```json
"stock_locations": [
  {"id": 1, "name": "Store", "type": "store",
   "label": "Stock Gudang Store", "is_active": true,
   "quantity_pieces": 12, "reserved_pieces": 12,
   "held_pieces": 0, "available_pieces": 0},
  {"id": 2, "name": "Gudang Belakang", "type": "external",
   "label": "Stock Gudang Luar Gudang Belakang", "is_active": true,
   "quantity_pieces": 20, "reserved_pieces": 12,
   "held_pieces": 0, "available_pieces": 8}
],
"total_quantity_pieces": 32,
"total_available_pieces": 8
```

Urut store dulu lalu gudang luar urut dibuat, termasuk lokasi qty 0.
Untuk daftar barang admin: tampilkan keterangan lokasi + qty tiap
lokasi + total dari field ini.

Stok masuk/operasi admin bisa diarahkan ke lokasi tertentu
(default lokasi store bila tidak dikirim):

- `POST /admin/inventory/initial-stock|restock`:
  `items[].stock_location_id` opsional.
- `POST /admin/inventory/operations/*` (mark-unsellable,
  receive-unsellable, restore-sellable, write-off-unsellable):
  `stock_location_id` opsional.
- `POST /admin/inventory/operations/adjust`: dengan
  `stock_location_id`, `counted_physical_qty` dan
  `expected_system_balance` adalah saldo qty **lokasi itu**; tanpa
  lokasi, saldo total agregat seperti sebelumnya (kenaikan masuk
  store, penurunan diambil store dulu lalu gudang luar).
- `POST /warehouse/products/{id}/adjust-qty` (gudang lama) kini
  berlaku untuk qty lokasi store; response qty-nya qty store.

## Order: alokasi per item

Response order (create draft, hold-line, confirm, revise, cancel,
detail) itemnya menyertakan:

```json
"allocations": [
  {"id": 10, "stock_location_id": 1, "location_name": "Store",
   "location_type": "store", "location_label": "Stock Gudang Store",
   "quantity_pieces": 12, "returned_pieces": 0, "status": "reserved"},
  {"id": 11, "stock_location_id": 2, "location_name": "Gudang Belakang",
   "location_type": "external",
   "location_label": "Stock Gudang Luar Gudang Belakang",
   "quantity_pieces": 12, "returned_pieces": 0, "status": "reserved"}
]
```

Status alokasi: `held` (hold draft) → `reserved` (confirmed) →
`consumed` (finalized). Draft tanpa hold: `allocations: []`.
Hold response (`data.hold.allocations`) juga menyertakan alokasi
held-nya. Sale/invoice tetap agregat tanpa rincian lokasi.

Cancel/revisi/hold kedaluwarsa mengembalikan reservasi ke lokasi asal
alokasi; retur terinspeksi sellable kembali ke lokasi asal penjualan
(store dulu sesuai urutan alokasi).

## Checklist per lokasi

Endpoint sama, sekarang berkelompok per lokasi ambil:

```
GET   /warehouse/checklists?status=pending|completed|all&search=
GET   /warehouse/checklists/{orderId}
PATCH /warehouse/checklists/{orderId}/items/{itemId}  {is_checked}
POST  /warehouse/checklists/{orderId}/complete        {stock_location_id?}
POST  /warehouse/checklists/{orderId}/reopen          {stock_location_id?}
```

- Akses: `warehouse` hanya kelompok store, `admin_gudang` hanya
  kelompok gudang luarnya, akun multi-akses warehouse+admin_gudang
  kedua kelompok itu, admin semua kelompok. Pesanan tanpa
  alokasi di lokasi aktor tidak muncul di daftar dan detailnya 404.
- Detail: `data.checklist_detail.groups[]` =
  `{location:{id,name,type,label}, checklist:{id,location,status,
  total_items,checked_items,completed_by,completed_at}, items:[...]}`
  dengan item qty lokasi itu saja (split antar lokasi tampil dalam
  pcs; qty utuh satu lokasi tampil satuan asal mis. box).
  `data.checklist_detail.items` tetap gabungan item lokasi terlihat
  aktor dan `checklist` agregatnya, untuk kompatibilitas UI lama.
- Daftar: tiap baris menyertakan `checklists[]` per lokasi +
  `checklist` agregat lokasi terlihat aktor. Status `pending` =
  belum semua lokasi terlihat selesai.
- Complete/reopen tanpa `stock_location_id` berlaku untuk checklist
  lokasi aktor sendiri; lokasi lain tidak ikut selesai.

## Hard delete barang

`DELETE /admin/products/{id}` `{version}` kini **menghapus permanen**
barang meski masih ada stok dan riwayat transaksi:

- Ditolak 422 `PRODUCT_DELETE_BLOCKED` hanya bila masih ada pesanan
  aktif **draft/confirmed** yang memuat barang (pesan menyebut nomor
  pesanannya, `error.details.active_order_numbers`) atau retur yang
  menunggu inspeksi.
- Stok per lokasi barang ikut terhapus. Riwayat pesanan/penjualan/
  invoice/retur/checklist/mutasi tetap tampil dari snapshot
  nama/kode/harga/qty; `product_id` di baris riwayat menjadi `null`.
- `can_delete` di payload inventory admin kini selalu `true`;
  penolakan pesanan aktif baru diketahui saat DELETE (tampilkan
  `error.message` apa adanya ke admin).
- Retur baru untuk barang yang sudah di-hard-delete ditolak 422
  `PRODUCT_DELETED`; riwayat penjualannya tetap bisa dilihat.

## Role gudang lama dihapus, checklist deduction, transfer, riwayat

- Role tinggal `administrator`/`admin_gudang`/`sales`; checklist
  akses karyawan hanya Sales + Admin Gudang. Endpoint
  `/admin/warehouse-users/*` dan `/warehouse/products/*` → `410
  ROLE_WAREHOUSE_REMOVED`. Akun gudang lama hasil migrasi menjadi
  `admin_gudang` (gudang luar aktif pertama) atau belum terikat
  (`admin_gudang_unbound: true`, `403
  ADMIN_GUDANG_LOCATION_REQUIRED`) sampai admin utama menugaskan
  lewat `PATCH /admin/employees/{id}` `{stock_location_id}`.
- Checklist kanonis `/checklists/...` (alias
  `/warehouse/checklists/...` tetap jalan): admin utama semua
  lokasi, admin_gudang hanya gudangnya. Complete/reopen admin
  multi-lokasi wajib `stock_location_id` (`422
  CHECKLIST_LOCATION_REQUIRED`). Grup: `can_mutate`,
  `stock_deducted(_at/_by)`; complete mengembalikan
  `data.stock_deduction{deducted_pieces, already_deducted,
  movements[]}`.
- Stok fisik per lokasi hanya berkurang setelah checklist lokasi
  itu lengkap, tepat sekali; sebelum itu reservasi menahan
  ketersediaan (payload: `physical_pieces` vs `available_pieces`).
  Finalize tidak mengurangi stok. Cancel/revisi sebelum lengkap
  melepas reservasi; sesudah lengkap restock. Retur sellable
  sebelum checklist = return offset (fisik tidak menggelembung).
- Realtime: `warehouse_checklist.changed` di
  `private-store.{storeId}.checklists.updates` dan
  `private-store.{storeId}.checklists.order.{orderId}`; payload
  ringkasan grup lokasi tanpa `can_mutate`.
- Transfer admin utama dua arah: `GET/POST
  /admin/inventory/transfers` (`product_id`,
  `to_stock_location_id` = id gudang luar yang terlibat,
  `quantity_pieces`, `direction?`
  `store_to_warehouse` (default bila absen) /
  `warehouse_to_store` untuk menarik stok gudang luar kembali ke
  store, `reason`, `idempotency_key?`). Respons transfer memuat
  `direction` + from/to sesuai arah sebenarnya; qty dibatasi stok
  tersedia lokasi asal (fisik − reservasi − hold), total tetap.
- Permintaan pindah stok gudang luar -> store: admin_gudang
  `POST /warehouse-transfer-requests` (`product_id`,
  `quantity_pieces`, `reason?`; gudang asal dari ikatan server,
  stok belum bergerak selagi `pending`, melebihi stok tersedia
  asal `422 INSUFFICIENT_AVAILABLE_STOCK`), daftar
  `GET /warehouse-transfer-requests?status?` (`data` array;
  admin_gudang hanya gudangnya, admin utama semua tokonya),
  admin utama `POST /admin/warehouse-transfer-requests/{id}/approve`
  (stok bergerak atomik, total tetap; stok tidak lagi cukup `422`
  dan tetap `pending`) atau `.../{id}/reject` (`reason?`, stok
  tidak bergerak). Sudah ditinjau tidak bisa ditinjau lagi `422
  WAREHOUSE_TRANSFER_REQUEST_NOT_PENDING`. Bentuk permintaan:
  `{id, product_id, product_name, product_code,
  from_stock_location_id, from_location_name,
  to_stock_location_id, to_location_name, quantity_pieces, reason,
  status, requested_by{id,name,username}, reviewed_by, reviewed_at,
  created_at}` di `data` (salinan di `data.request`). Notifikasi:
  admin utama `warehouse_transfer_request.created`, pengaju
  `warehouse_transfer_request.approved`/`rejected`.
- Riwayat: `GET /admin/inventory/movements` (admin, filter
  lokasi/item/tipe/referensi/tanggal) dan
  `GET /admin-gudang/stock-movements` (hanya gudang terikat),
  berupa daftar event: transfer tampil satu event
  `type: transfer`/`label: Transfer stok` dengan `quantity`,
  `from_location`/`to_location` (`{id,type,name,label}`),
  `from_balance_before/after`, `to_balance_before/after`,
  `total_before/after`, `actor{id,name,username}`,
  `occurred_at`, `transfer_id`/`reference{...}`,
  `transfer_direction` (`store_to_warehouse`/
  `warehouse_to_store`) dan `narrative` kalimat manusia siap
  tampil (siapa memindahkan berapa dari mana ke mana, sisa tiap
  lokasi, tanggal + jam WIB); semua tipe
  ber-`label` Bahasa Indonesia. Kontrak persis di
  `docs/api-contract.md` bagian Riwayat pergerakan stok.
