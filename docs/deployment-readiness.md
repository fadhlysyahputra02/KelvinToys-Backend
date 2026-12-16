# Checklist Kesiapan Deployment VPS Kelvin Toys

Dokumen ini adalah panduan kesiapan operasional (bukan eksekusi deploy).

---

## 1. Dependency Proses di VPS

| Proses | Peran | Pengelolaan |
|---|---|---|
| PHP-FPM / Nginx (Laravel API) | REST API & Sanctum auth | Systemd / Supervisor |
| MySQL 8.x | Database transaksional utama (`utf8mb4`) | Systemd (`bind-address = 127.0.0.1`) |
| Laravel Reverb | Server WebSocket realtime (WSS) | Supervisor (`php artisan reverb:start`) |
| Queue Worker | Pemrosesan broadcast/job async bila `QUEUE_CONNECTION` bukan `sync` | Supervisor (`php artisan queue:work`) |
| Laravel Scheduler | Menjalankan `app:release-expired-holds` tiap menit | Cron `* * * * * php artisan schedule:run` |

---

## 2. Konfigurasi Lingkungan Produksi (Checklist)

- [ ] `APP_ENV=production` dan `APP_DEBUG=false`
- [ ] `APP_LOCALE=id`
- [ ] `APP_KEY` unik produksi disimpan aman (tidak pernah di Git)
- [ ] `DB_USERNAME` menggunakan user khusus aplikasi (`kelvin_toys_app`), bukan `root`, tanpa `GRANT OPTION`
- [ ] MySQL tidak terbuka ke publik (port `3306` hanya lokal / firewall tertutup)
- [ ] `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`
- [ ] `CORS_ALLOWED_ORIGINS` dan `SANCTUM_STATEFUL_DOMAINS` hanya memuat domain produksi HTTPS yang sah
- [ ] `REPORT_BUSINESS_TIMEZONE=Asia/Jakarta` dan `INVOICE_DISPLAY_TIMEZONE=Asia/Jakarta`
- [ ] Reverse proxy Nginx meneruskan HTTPS untuk API dan WSS untuk Reverb
- [ ] Log rotation aktif untuk `storage/logs/laravel.log` dan log worker/Reverb

---

## 3. Deploy, Migrasi, & Restart Worker

- [ ] Backup database sebelum migrasi ke penyimpanan **di luar VPS**
- [ ] Uji restore backup pada database terpisah secara berkala
- [ ] Jalankan hanya `php artisan migrate --force` (DILARANG `migrate:fresh`, `migrate:refresh`, `db:wipe`)
- [ ] Jalankan `php artisan config:cache` dan `php artisan route:cache`
- [ ] Restart Reverb dan queue worker (`php artisan queue:restart`) setiap setelah deploy
- [ ] Jalankan verifikasi `GET /api/v1/health` dan `php artisan app:audit-inventory-invariants`

---

## 4. Monitoring & Rencana Rollback

- [ ] Pantau status proses API, MySQL, Reverb, queue worker, dan scheduler cron
- [ ] Pantau ruang disk, error rate log, dan backlog tabel `jobs`
- [ ] Frontend menangani reconnect WebSocket dan melakukan refresh stok terbaru (`GET /api/v1/inventory/products`) bila koneksi sempat terputus
- [ ] **Rollback aplikasi:** kembalikan release kode ke versi sebelumnya dan jalankan ulang worker **tanpa** menghapus transaksi baru yang sudah masuk ke database. Gunakan migrasi korektif additive jika rollback menyentuh schema.
