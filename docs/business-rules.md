# Aturan Bisnis — Kelvin Toys

Dokumen ini menjadi acuan resmi untuk tahap implementasi berikutnya. **Tahap 1 belum mengimplementasikan modul domain maupun tabel bisnis.**

## 1. Standar Representasi Data (Wajib)

- **Jumlah Stok:** Selalu disimpan dan dihitung sebagai **integer dalam satuan `pcs`** (mis. `BIGINT` / `INT` unsigned atau signed sesuai kebutuhan validasi), bukan pecahan atau float.
- **Nilai Uang:** Selalu disimpan dan dihitung menggunakan **presisi fixed-point / `DECIMAL`** (mis. `DECIMAL(15, 2)` di MySQL atau `brick/math` / integer sen/rupiah konsisten), **bukan floating-point biner (`FLOAT` / `DOUBLE`)** untuk mencegah galat pembulatan.

## 2. Role & Hak Akses

- Terdapat tiga role: **`administrator`** (admin utama), **`sales`**, dan **`admin_gudang`**. Role gudang lama (`warehouse`) dihapus; akun lamanya dimigrasi menjadi `admin_gudang`. Semua terikat satu toko (`store_id`).
- **`administrator`** memiliki akses pengelolaan:
  - Barang (produk)
  - Modal (HPP / harga beli)
  - Harga jual
  - Master customer
  - Stok
  - Akun karyawan (sales dan/atau admin gudang)
  - Pesanan
  - Pembayaran
  - Retur
  - Laporan
- **`sales`**:
  - **Tidak boleh** melihat modal, mengubah barang/harga, atau mengelola stok.
  - **Hanya boleh** mengakses detail pesanan milik sendiri.
  - **Boleh** melihat informasi booking stok berupa **nama sales** dan **jumlah**, tanpa memperoleh detail pesanan sales lain.
- **`admin_gudang`**:
  - Mengelola qty stok gudang luar yang ditugaskan kepadanya (tambah/edit/hapus qty, tanpa harga) dan mengerjakan **checklist pengambilan barang** alokasi gudang itu untuk pesanan `confirmed`/`finalized`. Admin utama mengerjakan checklist semua lokasi termasuk store. Draft/`cancelled` tidak masuk checklist. Revisi pesanan yang mengubah qty/satuan mereset centang item terkait dan membuka kembali checklist yang sudah selesai.
  - Stok gudang luar adalah **pindahan dari store, bukan stok baru**: tambah/edit qty naik oleh admin_gudang mengambil selisih dari stok tersedia store (ditolak bila melebihi fisik − reservasi − hold store), edit turun/hapus baris mengembalikan qty ke store, total agregat tidak berubah, dan pindahannya tercatat sebagai transfer. Stok baru hanya dari penerimaan supplier/koreksi opname admin utama.
  - Stok fisik tiap lokasi hanya berkurang setelah checklist lokasi itu lengkap terkonfirmasi (tepat sekali); sebelum lengkap reservasi mencegah oversell dan finalisasi tidak mengurangi stok.
  - Akun hasil migrasi yang belum terikat gudang luar tidak bisa checklist/stok sampai admin utama menugaskan.

## 3. Desain Autentikasi & Sesi (Untuk Tahap Berikutnya)

- Autentikasi belum diimplementasikan pada Tahap 1.
- Desain autentikasi harus mendukung **Flutter Android** dan **Flutter Web (browser)** secara aman:
  - Token-based authentication (mis. Laravel Sanctum personal access tokens untuk mobile dan/atau cookie + CSRF atau bearer token yang aman untuk web) dengan HTTPS pada produksi dan penyimpanan token aman di klien.
  - Kebijakan sesi per role:
    - **`sales`** dan **`admin_gudang`**: hanya boleh memiliki **satu sesi aktif**; login di perangkat lain **ditolak** (`409 SALES_ALREADY_LOGGED_IN` untuk sales, `409 ACCOUNT_ALREADY_LOGGED_IN` untuk admin gudang) sampai perangkat utama logout atau sesinya kedaluwarsa (token mobile maks. `SANCTUM_TOKEN_EXPIRATION`, sesi Web maks. `SESSION_LIFETIME` tanpa aktivitas). Reset password/penonaktifan oleh admin mencabut sesi dan membebaskan kunci.
    - **`administrator`**: dapat memiliki **beberapa sesi aktif** sekaligus.

## 4. Produk, Satuan, & Harga (Diimplementasikan pada Tahap 3A)

- Produk berbasis **`pcs`**.
- Isi `pcs` per `dus` (`pieces_per_box`, integer positif `>= 1`) diatur per produk; **satu `dus` hanya satu kode barang**.
- `item_code` diperlakukan **case-insensitive** (di-trim dan dinormalisasi huruf kapital) dengan unique constraint di database.
- Harga jual `pcs` (`selling_price_piece`) dan harga jual `dus` (`selling_price_box`) dapat diatur berbeda, disimpan sebagai `DECIMAL(15, 2)`, dan harus non-negatif (`>= 0`). Penggunaan harga nol pada transaksi akan diputuskan pada modul transaksi.
- **Tidak ada** gambar produk dan **tidak ada** kebutuhan barcode.
- **Kebijakan Hapus Barang (Hard Delete Terbatas):** Administrator dapat melakukan **hard delete permanen** hanya untuk produk yang belum memiliki stok (`sellable_stock = 0`) dan belum memiliki histori operasional (`has_stock_history = false`, tidak ada `stock_receipt_items` / `stock_movements`). Barang yang sudah pernah dipakai hanya boleh dinonaktifkan (`is_active = false`). Setelah produk dihapus permanen, `item_code` **boleh digunakan kembali** dengan ID produk baru, sedangkan log audit penghapusan tetap dipertahankan.
- Nama produk yang sama atau mirip memunculkan peringatan kandidat untuk dikonfirmasi (`acknowledge_similar_name`), bukan otomatis ditolak.
- **Status Modul Lanjutan (Deferred):** Modul **booking/pesanan**, **barang rusak/penyesuaian stok**, **retur**, dan **laporan laba** belum dibuat pada Tahap 4A. Saldo stok layak jual (`sellable_stock`), modal acuan terbaru (`latest_cost_piece`), dan peringatan harga jual di bawah modal telah diimplementasikan pada Tahap 4A.
- Skala data awal diperkirakan ~10.000 produk dengan < 5 pengguna aktif.

## 5. Pemesanan, Booking, & Konkurensi Stok

- Konfirmasi pesanan oleh `sales` memindahkan temporary hold (atau membuat booking stok) menjadi **confirmed reservation**, dan **belum** mengurangi stok layak jual tercatat.
- Draft pesanan aktif dapat memiliki **temporary hold** (`stock_holds`, TTL default `180` detik, diperpanjang lewat heartbeat `45` detik) yang ikut mengurangi `available_stock`.
- Rumus ketersediaan:
  $$\text{Stok Tersedia} = \text{Stok Layak Jual Tercatat} - \text{Confirmed Booking Aktif} - \text{Temporary Hold Aktif}$$
- Backend **wajib mencegah booking melebihi stok tersedia** meskipun beberapa `sales` melakukan konfirmasi secara bersamaan (harus ditangani secara atomik, mis. transaksi database + `SELECT ... FOR UPDATE` / pessimistic locking).
- `sales` **tidak boleh** mengubah atau membatalkan pesanan yang sudah dikonfirmasi.
- `administrator` boleh merevisi atau membatalkan pesanan sebelum finalisasi; booking stok harus ikut disesuaikan secara atomik.
- Finalisasi oleh `administrator` mengurangi stok layak jual tercatat dan menyelesaikan booking secara **atomik**.

## 6. Diskon, Pembayaran, & Transaksi Final

- Diskon per item hanya boleh diberikan oleh `administrator`.
- Pembayaran wajib **lunas** (tidak ada piutang), dengan metode:
  - `cash`
  - `transfer`
  - campuran (`cash` + `transfer`)
- Transaksi yang sudah **final tidak boleh diedit diam-diam**; koreksi harus melalui mekanisme pembatalan atau retur tercatat.

## 7. Retur Barang

- Mendukung **retur sebagian** (partial return).
- Mendukung **refund** dan **pemeriksaan kondisi barang**.
- Barang yang dinyatakan **rusak tidak kembali ke stok layak jual**.

## 8. Laporan & Harga Pokok / Modal (Keputusan Final: Latest Cost Reference)

- Metode modal yang digunakan adalah **Latest Cost Reference** (modal acuan terbaru per `pcs`), **bukan** *moving weighted average* atau FIFO.
- Setiap produk memiliki `latest_cost_piece` (`DECIMAL(15, 2)`, `nullable` jika belum ditetapkan; dibedakan dari `0.00`).
- Perubahan modal berlaku untuk transaksi yang difinalisasi setelah perubahan; transaksi final sebelumnya dan histori penerimaan lama **tidak** dihitung ulang.
- Perubahan modal tidak otomatis mengubah harga jual.
- Pesanan booking nantinya mengambil snapshot modal acuan saat finalisasi admin dan menyimpannya pada detail transaksi.
- Retur nantinya memakai modal dan harga transaksi asal.
- Laporan yang dihasilkan adalah **laba kotor** (menggunakan modal acuan saat transaksi, bukan penelusuran actual cost per batch), bukan laba bersih.

## 9. Customer & Retensi Data (Master Customer Diimplementasikan pada Tahap 3B)

- Customer langganan adalah record pada master customer (`customers`), dipilih melalui **master customer dan ID (`customer_id`)**, bukan pencocokan nama teks bebas.
- Nama tidak harus unik karena dua customer dapat memiliki nama yang sama; nama sama/mirip menampilkan kandidat untuk diperiksa administrator (`acknowledge_similar_name`).
- Tidak ada hard delete dan tidak ada fitur gabung customer pada Tahap 3B; penonaktifan (`is_active = false`) mempertahankan record.
- Customer nonaktif tidak dapat dipilih untuk pesanan baru.
- **Penonaktifan otomatis:** customer aktif yang penjualan final terakhirnya sudah **lebih dari 15 hari** lalu dinonaktifkan otomatis oleh scheduler harian (`app:deactivate-inactive-customers`, 00.15 Asia/Jakarta). Patokannya transaksi **terakhir**, bukan jumlah riwayat — customer yang dulu sering beli tetap nonaktif bila 15 hari tidak bertransaksi. Customer yang belum pernah beli dinonaktifkan bila sudah lebih dari 15 hari sejak dibuat. Hanya penjualan final satu toko yang dihitung; pesanan batal/belum final tidak dihitung.
- **Acuan untuk Tahap Pesanan Nanti (Belum Diimplementasikan pada Tahap 3B):**
  - `customer_id` menunjuk master customer jika dipilih; nama yang diketik manual pada pesanan **bukan** master customer walaupun tulisannya sama.
  - Nama customer saat transaksi perlu disimpan sebagai **snapshot** pada transaksi.
  - Klasifikasi dan riwayat transaksi tidak berubah otomatis apabila master customer kemudian diubah nama atau dinonaktifkan.
- Terdapat permintaan retensi **3 bulan** untuk transaksi customer manual/non-langganan, namun **retensi belum diimplementasikan** dan **JANGAN membuat job/scheduler penghapusan data otomatis** sebelum kebijakan final ditetapkan.

## 10. Invoice & Audit Trail

- **Invoice:**
  - Maksimal **15 baris item per halaman**.
  - Halaman lanjutan **tidak** mengulang header/footer penuh.
  - Nomor SI tidak ditampilkan pada invoice, namun **ID transaksi unik internal** tetap diperlukan.
- **Audit Trail:**
  - Semua perubahan sensitif harus dapat diaudit dengan mencatat **pelaku sebenarnya** serta **nilai sebelum dan sesudah**.

## 11. Poin yang Belum Diputuskan (Membutuhkan Konfirmasi Pemilik Produk)

1. **Jenis Diskon per Item:** Apakah nominal tetap, persentase, atau keduanya.
2. **Kebijakan Retensi 3 Bulan (Customer Manual/Non-Langganan):** Mekanisme penghapusan/arsip dan dampaknya terhadap riwayat stok serta laporan laba kotor belum final.
3. **Detail Printer & Kertas Invoice:** Ukuran kertas, tipe printer (dot-matrix/thermal/laser/A4/continuous form), dan layout persis belum ditentukan.
