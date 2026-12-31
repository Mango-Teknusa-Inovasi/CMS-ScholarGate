# Panduan Migrasi Penuh ke Hosting Baru (v2.5.2)

Panduan ini mencakup langkah migrasi **zero data loss** untuk CMS ScholarGate beserta modul PPID, media, dan konfigurasi terenkripsi ke hosting baru (VPS Linux maupun Shared Hosting / cPanel / Hostinger).

---

## 1. Persiapan & Backup dari Hosting Lama

### A. Catat `APP_KEY` & Konfigurasi `.env` (Wajib Sama!)
> [!CAUTION]
> **Jangan jalankan `php artisan key:generate` baru** di hosting tujuan jika Anda memulihkan database yang sudah ada.
> Data terenkripsi berikut bergantung pada `APP_KEY` lama:
> - Jawaban, event, dan notifikasi modul **PPID**
> - Konfigurasi penyimpanan `storage.configuration`
> - Secret Instagram (`instagram_scraper_api_key`, `instagram_session_cookie`, `instagram_proxy_url`)

Salin secara aman nilai berikut dari `.env` hosting lama (jangan kirim via chat publik atau commit ke Git):
- `APP_KEY`
- `FILESYSTEM_DISK`, `R2_*` / `S3_*`
- `MAIL_*`
- `OPENAI_*` (jika diset via `.env`)

### B. Backup Database (Pilih Salah Satu)
1. **Portable JSON v3 via Admin CMS (Disarankan untuk pindah engine MySQL ↔ PostgreSQL)**
   - Buka `/admin/backups` → klik **Buat Backup** → unduh file `.zip`/`.json`.
   - Sudah mencakup **seluruh 27 tabel** (konten CMS, pengaturan/sistem, plugin, dan **7 tabel modul PPID**) termasuk kolom `media.variants` dan `users.ppid_roles`.
   - *Catatan*: `storage.configuration` sengaja dilewati saat restore agar tidak gagal dekripsi lintas environment; atur ulang penyimpanan via `/admin/storage` bila diperlukan.
2. **Dump SQL Fisik via CLI (Disarankan untuk pindah sesama engine DB)**
   ```bash
   ./scripts/backup-db.sh
   # Output: backups/scholargate_YYYYMMDD_HHMMSS.sql.gz
   ```

### C. Backup Lampiran & Media
- **Jika menggunakan Cloudflare R2 / S3 (`FILESYSTEM_DISK=r2` atau `s3`)**: seluruh media publik sudah berada di object storage — cukup arahkan hosting baru ke bucket yang sama.
- **Jika menggunakan disk lokal**: arsipkan folder:
  ```bash
  tar -czf scholargate_storage.tar.gz storage/app/public storage/app/private
  ```
- **Lampiran Modul PPID**: lakukan juga **Export Cadangan PPID** (terenkripsi AES-256) dari `/admin/ppid` jika Anda menyimpan dokumen/lampiran privat PPID.

---

## 2. Siapkan Hosting Baru

### Kebutuhan Minimum
- **PHP 8.3** (minimal 8.2) dengan ekstensi: `mbstring`, `pdo`, `pdo_pgsql` atau `pdo_mysql`, `gd`, `fileinfo`, `curl`, `zip`, `openssl`.
- **Composer 2.x** dan **Git**.
- **Node.js tidak wajib di server** — `public/build/` bisa dikompilasi di laptop/CI lalu diunggah.
- Web server document root diarahkan langsung ke folder **`public/`**.

### Clone & Install
```bash
git clone https://github.com/Mango-Teknusa-Inovasi/CMS-ScholarGate.git .
git checkout v2.5.2   # atau branch main

composer install --no-dev --optimize-autoloader --no-interaction
```

### Konfigurasi `.env` Produksi
Salin dari `.env.example`, lalu pastikan nilai berikut benar:
```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://domain-baru.sch.id
APP_KEY=<APP_KEY_DARI_HOSTING_LAMA>
ALLOW_INSTALL=false

DB_CONNECTION=pgsql   # atau mysql / mariadb
DB_HOST=127.0.0.1
DB_PORT=5432          # atau 3306
DB_DATABASE=<nama_db>
DB_USERNAME=<user_db>
DB_PASSWORD=<password_db>

FILESYSTEM_DISK=r2    # atau public
```

---

## 3. Restore Database & Media di Hosting Baru

### Opsi A — Restore Portable JSON v3 (Lintas Engine / Web UI)
1. Jalankan migrasi awal terlebih dahulu:
   ```bash
   php artisan migrate --force
   ```
2. Buat akun super admin sementara atau login via CLI (`php artisan scholargate:create-admin`) untuk mengakses `/admin/backups`.
3. Upload file backup v3 → pilih mode **Replace (Full Restore)** (centang `include_users` hanya jika diperlukan).
4. Setelah selesai, reset password admin bila `include_users` dicentang dan periksa ulang `/admin/storage`.

### Opsi B — Restore SQL Fisik (Sesama Engine DB)
```bash
./scripts/restore-db.sh backups/scholargate_YYYYMMDD_HHMMSS.sql.gz --force
php artisan migrate --force
```

### Upload Aset Frontend & Media
- Upload hasil `npm run build` lokal ke `public/build/` (ganti folder lama secara atomik).
- Jika memakai disk lokal, ekstrak `scholargate_storage.tar.gz` ke root aplikasi lalu jalankan:
  ```bash
  php artisan storage:link
  ```

---

## 4. Finalisasi Keamanan & Cache Produksi

```bash
# Kunci status instalasi (wajib agar StorageConfiguration & plugin aktif berjalan)
touch storage/app/installed

# Permission folder (sesuaikan user web server)
chmod -R 775 storage bootstrap/cache

# Rebuild cache produksi
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### Hardening Web Server (Nginx)
Pastikan blokir eksekusi PHP di folder upload aktif (sudah tersedia di `docker/nginx.conf`):
```nginx
location ~* ^/storage/.*\.php$ {
    deny all;
    return 403;
}

location ~ \.php$ {
    try_files $uri =404;
    ...
}
```

### Cron Scheduler (Wajib untuk PPID)
Tambahkan di crontab (`crontab -e`):
```cron
* * * * * cd /path/ke/aplikasi && php artisan schedule:run >> /dev/null 2>&1
```

---

## 5. Verifikasi (Smoke Test) Sebelum & Sesudah Cutover DNS

- [ ] `GET /` mengembalikan HTTP `200` dan gambar/font tampil normal.
- [ ] `GET /api/v1/settings/public` mengembalikan HTTP `200` (tidak ada key rahasia yang bocor).
- [ ] Login ke `/admin/login` berhasil dan seluruh menu (Artikel, Media, Backup, Settings, PPID) terbuka normal.
- [ ] `/admin/storage` menampilkan provider penyimpanan yang sesuai (R2/S3/lokal).
- [ ] Pengaturan Instagram / AI tetap terbaca (bukti `APP_KEY` cocok).
- [ ] Jika menggunakan OAuth/OIDC, perbarui **Redirect URI** di console Google/GitHub/Keycloak/Authentik ke domain baru (`/auth/{provider}/callback`).
- [ ] Pastikan `/install` tidak dapat diakses (`ALLOW_INSTALL=false` + `storage/app/installed` ada).
- [ ] Setelah stabil, hapus file backup `.sql.gz` / `.tar.gz` sementara dari direktori publik dan rotasi kredensial SSH/DB bila diperlukan.
