# Kontrak API Transfer Gudang Luar (rombak 2026-12-30)

Semua respons envelope `{success,data}` / `{success:false,error:{code,message,details}}`. Waktu ISO-8601; frontend tampilkan WIB.

## Buat kiriman supplier (admin utama)
`POST /api/v1/stock-transfer-orders/supplier-inbounds`
```json
{"warehouse_stock_location_id":2,"items":[{"product_id":10,"quantity_pieces":50},{"product_id":11,"quantity_pieces":20}],"note":"Kiriman supplier","idempotency_key":"unik"}
```
201 data transfer `type=supplier_inbound,status=awaiting_receipt`. Stok belum tercatat. Admin gudang gudang tujuan ternotifikasi.

## Buat mutasi gudang luar ke Store (admin utama / admin gudang asal)
`POST /api/v1/stock-transfer-orders/mutations` payload sama (alias `POST /api/v1/stock-transfer-orders` dengan `type=warehouse_to_store`). Multi-item. Admin utama bebas memilih gudang luar tokonya; admin gudang hanya dari gudang tugasnya (`warehouse_stock_location_id` boleh dikosongkan, server memakai ikatan gudangnya; gudang lain/toko lain ditolak 403 `ADMIN_GUDANG_WAREHOUSE_FORBIDDEN`). Item wajib punya stok tersedia di gudang asal (fisik − reservasi pesanan/hold/mutasi lain), selain itu 422 `INSUFFICIENT_AVAILABLE_STOCK`. 201 `type=warehouse_to_store,status=awaiting_handover`. Qty direncanakan ter-reservasi mutasi (`transfer_reserved_pieces`) sehingga tidak bisa dialokasikan sales/oversell. Pihak lawan ternotifikasi: buatan admin utama -> admin gudang asal; buatan admin gudang -> admin utama.

## Checklist penyerahan (admin gudang asal)
`POST /api/v1/stock-transfer-orders/{id}/handover`
```json
{"items":[{"item_id":1,"quantity_pieces":48,"discrepancy_note":"2 pcs rusak"}]}
```
Semua item wajib tepat sekali. Status `awaiting_receipt`, stok gudang belum berkurang. Admin utama ternotifikasi.

## Checklist penerimaan
`POST /api/v1/stock-transfer-orders/{id}/receive` payload sama.
- Supplier: hanya admin gudang tujuan; stok gudang bertambah qty diterima sebagai stok baru, Store tidak berkurang.
- Mutasi: hanya admin utama; qty diterima <= qty diserahkan; stok gudang berkurang dan Store bertambah qty diterima.
Status `completed`, pihak lain ternotifikasi. Submit ulang ditolak `INVALID_TRANSFER_STATUS`.

## Batal
`POST /api/v1/stock-transfer-orders/{id}/cancel`; reservasi mutasi dilepas, stok tidak bergerak, pihak lawan ternotifikasi (`stock_transfer_order.cancelled`), `cancelled_by/at` tercatat. Admin utama boleh batal kapan pun sebelum `completed`. Pembuat admin gudang hanya boleh batal mutasinya sendiri sebelum checklist penyerahan disubmit (`awaiting_handover`); sesudah penyerahan hanya admin utama. Transfer `completed`/`cancelled` tidak bisa dibatalkan (422 `INVALID_TRANSFER_STATUS`).

## Riwayat transfer khusus
`GET /api/v1/stock-transfer-orders?type=supplier_inbound|warehouse_to_store&status=awaiting_handover|awaiting_receipt|completed|cancelled&per_page=25`
`GET /api/v1/stock-transfer-orders/{id}`
Admin utama: semua transfer tokonya. Admin gudang: hanya gudangnya. Data: `items[]` dengan `planned_pieces,handed_over_pieces,received_pieces,handover_difference_pieces,receipt_difference_pieces,discrepancy_note`, lokasi asal/tujuan, `created_by,handed_over_by,received_by,cancelled_by` + waktu, `status_label`, `narrative`, pagination pada daftar.

## Koreksi qty admin gudang
`POST/PATCH/DELETE /api/v1/admin-gudang/products...` seperti sebelumnya, tetapi naik/turun/hapus ber-qty langsung mengoreksi gudang itu saja; Store tidak berubah, admin utama ternotifikasi, log `external_warehouse_correction`. Tidak boleh di bawah reservasi pesanan+hold+mutasi (`STOCK_LOCATION_QTY_BELOW_BOOKED`).

## Endpoint lama ditutup 410 `TRANSFER_FLOW_CHANGED`
- `POST /api/v1/admin/inventory/transfers` (transfer instan)
- `/api/v1/warehouse-transfer-requests*` dan `/api/v1/admin/warehouse-transfer-requests*` (pengajuan/persetujuan lama)

Error lain: `INSUFFICIENT_AVAILABLE_STOCK`, `CHECKLIST_ITEMS_MISMATCH`, `RECEIVED_EXCEEDS_HANDED_OVER`, `IDEMPOTENCY_CONFLICT`, `STOCK_LOCATION_INVALID`, `ADMIN_GUDANG_WAREHOUSE_FORBIDDEN`, `ADMIN_GUDANG_LOCATION_REQUIRED`, `INVALID_TRANSFER_STATUS`, `FORBIDDEN`, `NOT_FOUND`. Notifikasi tiap tahap ke pihak lawan: dibuat (`stock_transfer_order.mutation_requested`/`supplier_inbound_created`), diserahkan (`handed_over`), diterima (`mutation_received`/`supplier_received`), dibatalkan (`cancelled`). `narrative` menyebut dibuat/diserahkan/diterima/dibatalkan oleh siapa.
