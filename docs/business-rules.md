# Aturan Bisnis — Kelvin Toys

Dokumen ini menjadi acuan resmi untuk tahap implementasi berikutnya. **Tahap 1 belum mengimplementasikan modul domain maupun tabel bisnis.**

## 1. Standar Representasi Data (Wajib)

- **Jumlah Stok:** Selalu disimpan dan dihitung sebagai **integer dalam satuan `pcs`** (mis. `BIGINT` / `INT` unsigned atau signed sesuai kebutuhan validasi), bukan pecahan atau float.
- **Nilai Uang:** Selalu disimpan dan dihitung menggunakan **presisi fixed-point / `DECIMAL`** (mis. `DECIMAL(15, 2)` di MySQL atau `brick/math` / integer sen/rupiah konsisten), **bukan floating-point biner (`FLOAT` / `DOUBLE`)** untuk mencegah galat pembulatan.

## 2. Role & Hak Akses

- Terdapat dua role: **`administrator`** dan **`sales`**.
- **`administrator`** memiliki akses pengelolaan:
  - Barang (produk)
  - Modal (HPP / harga beli)
  - Harga jual
  - Master customer
  - Stok
  - Akun sales
  - Pesanan
  - Pembayaran
  - Retur
  - Laporan
- **`sales`**:
  - **Tidak boleh** melihat modal, mengubah barang/harga, atau mengelola stok.
  - **Hanya boleh** mengakses detail pesanan milik sendiri.
  - **Boleh** melihat informasi booking stok berupa **nama sales** dan **jumlah**, tanpa memperoleh detail pesanan sales lain.

## 3. Desain Autentikasi & Sesi (Untuk Tahap Berikutnya)

- Autentikasi belum diimplementasikan pada Tahap 1.
- Desain autentikasi harus mendukung **Flutter Android** dan **Flutter Web (browser)** secara aman:
  - Token-based authentication (mis. Laravel Sanctum personal access tokens untuk mobile dan/atau cookie + CSRF atau bearer token yang aman untuk web) dengan HTTPS pada produksi dan penyimpanan token aman di klien.
  - Kebijakan sesi per role:
    - **`sales`**: hanya boleh memiliki **satu sesi aktif**; login baru otomatis membatalkan/mencabut sesi lama.
    - **`administrator`**: dapat memiliki **beberapa sesi aktif** sekaligus.

## 4. Produk, Satuan, & Harga (Diimplementasikan pada Tahap 3A)

- Produk berbasis **`pcs`**.
- Isi `pcs` per `dus` (`pieces_per_box`, integer positif `>= 1`) diatur per produk; **satu `dus` hanya satu kode barang**.
- `item_code` diperlakukan **case-insensitive** (di-trim dan dinormalisasi huruf kapital) dengan unique constraint di database.
- Harga jual `pcs` (`selling_price_piece`) dan harga jual `dus` (`selling_price_box`) dapat diatur berbeda, disimpan sebagai `DECIMAL(15, 2)`, dan harus non-negatif (`>= 0`). Penggunaan harga nol pada transaksi akan diputuskan pada modul transaksi.
- **Tidak ada** gambar produk, **tidak ada** kebutuhan barcode, dan **tidak ada** penghapusan permanen barang (gunakan `is_active`).
- Nama produk yang sama atau mirip memunculkan peringatan kandidat untuk dikonfirmasi (`acknowledge_similar_name`), bukan otomatis ditolak.
- **Status Modul Lanjutan (Deferred):** Field/modul **stok (qty)**, **modal (HPP)**, dan **peringatan harga jual di bawah modal** belum dibuat pada Tahap 3A; akan dikelola melalui pergerakan stok dan modul modal pada tahap berikutnya.
- Skala data awal diperkirakan ~10.000 produk dengan < 5 pengguna aktif.

## 5. Pemesanan, Booking, & Konkurensi Stok

- Konfirmasi pesanan oleh `sales` membuat **booking stok**, dan **belum** mengurangi stok layak jual tercatat.
- Rumus ketersediaan:
  $$\text{Stok Tersedia} = \text{Stok Layak Jual Tercatat} - \text{Booking Aktif}$$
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

## 8. Laporan & Harga Pokok (Modal)

- Laporan yang dihasilkan adalah **laba kotor**, bukan laba bersih.
- **Harga pokok transaksi (snapshot modal)** harus disimpan pada transaksi agar laporan historis lama tidak berubah ketika modal produk diperbarui di masa depan.

## 9. Customer & Retensi Data (Master Customer Diimplementasikan pada Tahap 3B)

- Customer langganan adalah record pada master customer (`customers`), dipilih melalui **master customer dan ID (`customer_id`)**, bukan pencocokan nama teks bebas.
- Nama tidak harus unik karena dua customer dapat memiliki nama yang sama; nama sama/mirip menampilkan kandidat untuk diperiksa administrator (`acknowledge_similar_name`).
- Tidak ada hard delete dan tidak ada fitur gabung customer pada Tahap 3B; penonaktifan (`is_active = false`) mempertahankan record.
- Customer nonaktif tidak dapat dipilih untuk pesanan baru.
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
2. **Metode Perhitungan Modal:** Rekomendasi adalah *moving weighted average*, namun statusnya masih menunggu persetujuan final.
3. **Kebijakan Retensi 3 Bulan (Customer Manual/Non-Langganan):** Mekanisme penghapusan/arsip dan dampaknya terhadap riwayat stok serta laporan laba kotor belum final.
4. **Detail Printer & Kertas Invoice:** Ukuran kertas, tipe printer (dot-matrix/thermal/laser/A4/continuous form), dan layout persis belum ditentukan.
