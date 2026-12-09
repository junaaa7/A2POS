# Panduan Deployment Produksi — A2POS v1.0.0

Dokumen ini menjelaskan langkah-langkah deployment produksi **A2POS** (Laravel 13 REST API + Vue 3 TypeScript PWA) pada server Ubuntu 24.04 LTS dengan Nginx, PHP-FPM, MySQL 8, Supervisor, dan SSL/TLS Certbot.

---

## 1. Prasyarat Server Produksi

- **Sistem Operasi:** Ubuntu 24.04 LTS (minimal 2 vCPU, 2 GB RAM, 40 GB SSD).
- **Web Server:** Nginx 1.24+
- **PHP:** PHP 8.4 atau 8.5 (`php-fpm`, `php-cli`) beserta ekstensi wajib:
  - `sodium` (penandatanganan lisensi Ed25519)
  - `pdo_mysql`, `mysqli`
  - `gd` (render PDF/gambar)
  - `zip` (ekspor Excel `.xlsx` & Backup Data Toko `.zip`)
  - `mbstring`, `xml`, `bcmath`, `curl`, `intl`, `fileinfo`
- **Database:** MySQL 8.0+ (UTF8MB4, InnoDB)
- **Build Frontend:** Node.js 20 LTS / 22 LTS + npm
- **Process Manager & SSL:** `supervisor`, `certbot` + `python3-certbot-nginx`
- **Domain:** Disarankan memisahkan subdomain:
  - API Backend: `https://api.domainanda.com`
  - PWA Frontend: `https://app.domainanda.com`

### Instalasi Dependensi Ubuntu 24.04 LTS

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y nginx mysql-server supervisor certbot python3-certbot-nginx unzip git curl
sudo add-apt-repository ppa:ondrej/php -y
sudo apt update
sudo apt install -y php8.4-fpm php8.4-cli php8.4-mysql php8.4-gd php8.4-zip \
  php8.4-mbstring php8.4-xml php8.4-bcmath php8.4-curl php8.4-intl php8.4-sodium
```

Verifikasi ekstensi kritikal:

```bash
php -m | grep -E "sodium|zip|pdo_mysql|gd|mbstring|xml"
```

---

## 2. Persiapan Database & Direktori Aplikasi

```bash
sudo mkdir -p /var/www/a2pos
sudo chown -R www-data:www-data /var/www/a2pos
```

Buat database MySQL khusus produksi (jangan gunakan `root`):

```sql
CREATE DATABASE a2pos_prod CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'a2pos_user'@'localhost' IDENTIFIED BY 'GANTI_PASSWORD_KUAT_DISINI';
GRANT ALL PRIVILEGES ON a2pos_prod.* TO 'a2pos_user'@'localhost';
FLUSH PRIVILEGES;
```

---

## 3. Setup Backend Laravel 13 (`/var/www/a2pos/backend`)

### 3.1 Instalasi Dependensi & Konfigurasi `.env`

```bash
cd /var/www/a2pos/backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Edit `/var/www/a2pos/backend/.env` dengan nilai produksi:

```dotenv
APP_NAME="A2POS"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.domainanda.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=a2pos_prod
DB_USERNAME=a2pos_user
DB_PASSWORD=GANTI_PASSWORD_KUAT_DISINI

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database

SANCTUM_STATEFUL_DOMAINS=app.domainanda.com
CORS_ALLOWED_ORIGINS=https://app.domainanda.com

# Offline Sync & Idempotency
A2POS_IDEMPOTENCY_TTL_HOURS=48

# Lisensi Komersial Ed25519
A2POS_LICENSE_ENFORCE=true
A2POS_LICENSE_OFFLINE_GRACE_DAYS=7
A2POS_LICENSE_PRIVATE_KEY=
A2POS_LICENSE_PUBLIC_KEY=
```

### 3.2 Generasi Pasangan Kunci Ed25519

Jalankan perintah generator keypair di server produksi:

```bash
php artisan a2pos:license-keygen --write
```

> **PERINGATAN KEAMANAN:**
> - `A2POS_LICENSE_PRIVATE_KEY` **HANYA** boleh berada di `/var/www/a2pos/backend/.env` dengan izin file `chmod 600 .env`.
> - **JANGAN PERNAH** menyalin `A2POS_LICENSE_PRIVATE_KEY` ke `frontend/.env`, repository Git, atau sisi klien.
> - Simpan salinan terenkripsi private key di password manager / KMS untuk pemulihan bencana (*disaster recovery*).

### 3.3 Migrasi, Seeding Awal & Optimasi Produksi

```bash
php artisan migrate --force
php artisan db:seed --class=RolePermissionSeeder --force
php artisan db:seed --class=PlanSeeder --force
php artisan storage:link

# Optimasi cache Laravel 13
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# Izin direktori
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
```

---

## 4. Build Frontend PWA (`/var/www/a2pos/frontend`)

Edit `/var/www/a2pos/frontend/.env.production`:

```dotenv
VITE_APP_NAME="A2POS"
VITE_APP_SHORT_NAME="A2POS"
VITE_APP_VERSION="1.0.0"
VITE_APP_ENV="production"

VITE_API_BASE_URL="https://api.domainanda.com/api/v1"
VITE_API_ORIGIN="https://api.domainanda.com"
VITE_API_TIMEOUT=15000

VITE_DEFAULT_CURRENCY="IDR"
VITE_DEFAULT_LOCALE="id-ID"
VITE_STORAGE_PREFIX="a2pos"

VITE_SYNC_INTERVAL_MS=30000
VITE_SYNC_MAX_RETRY=5

# HANYA PUBLIC KEY (salin dari output php artisan a2pos:license-keygen)
VITE_LICENSE_PUBLIC_KEY="TEMPEL_PUBLIC_KEY_BASE64_DISINI"

VITE_PRINT_BRIDGE_WS_URL="ws://127.0.0.1:8181"
```

Build bundel produksi & Service Worker:

```bash
cd /var/www/a2pos/frontend
npm ci
npm run build
```

Pastikan output menghasilkan `dist/index.html`, `dist/manifest.webmanifest`, dan `dist/sw.js`.

---

## 5. Konfigurasi Nginx (Terpisah API & PWA + SSL/TLS 1.3)

### 5.1 Virtual Host API (`/etc/nginx/sites-available/a2pos-api.conf`)

```nginx
server {
    listen 80;
    server_name api.domainanda.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name api.domainanda.com;

    root /var/www/a2pos/backend/public;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/api.domainanda.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/api.domainanda.com/privkey.pem;
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers on;

    client_max_body_size 15M;

    # Security Headers tambahan (selaras dengan SecurityHeaders middleware)
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_read_timeout 60;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

### 5.2 Virtual Host Frontend PWA (`/etc/nginx/sites-available/a2pos-app.conf`)

```nginx
server {
    listen 80;
    server_name app.domainanda.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name app.domainanda.com;

    root /var/www/a2pos/frontend/dist;
    index index.html;

    ssl_certificate     /etc/letsencrypt/live/app.domainanda.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/app.domainanda.com/privkey.pem;
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers on;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    add_header Permissions-Policy "geolocation=(), microphone=(), camera=(self), usb=(self), serial=(self)" always;

    # Service Worker & Manifest WAJIB tidak di-cache agresif agar update PWA terdeteksi instan
    location = /sw.js {
        add_header Cache-Control "no-cache, no-store, must-revalidate" always;
        expires 0;
        try_files $uri =404;
    }

    location = /manifest.webmanifest {
        add_header Cache-Control "no-cache, must-revalidate" always;
        try_files $uri =404;
    }

    # Aset hash immutable dapat di-cache 1 tahun
    location /assets/ {
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }

    # Vue Router History Mode fallback
    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

Aktifkan virtual host dan terbitkan sertifikat SSL Certbot:

```bash
sudo ln -s /etc/nginx/sites-available/a2pos-api.conf /etc/nginx/sites-enabled/
sudo ln -s /etc/nginx/sites-available/a2pos-app.conf /etc/nginx/sites-enabled/
sudo certbot --nginx -d api.domainanda.com -d app.domainanda.com
sudo nginx -t && sudo systemctl reload nginx
```

---

## 6. Supervisor (Queue Worker) & Cron Job Scheduler

### 6.1 Supervisor (`/etc/supervisor/conf.d/a2pos-worker.conf`)

```ini
[program:a2pos-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/a2pos/backend/artisan queue:work database --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/www/a2pos/backend/storage/logs/worker.log
stopwaitsecs=3600
```

Aktifkan worker:

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start a2pos-worker:*
```

### 6.2 Laravel Scheduler (Cron)

Scheduler di `backend/routes/console.php` sudah menjadwalkan:
- `00:05` harian: `a2pos:check-expired-licenses`
- `01:00` harian: `a2pos:prune-idempotency-keys`

Tambahkan cron untuk user `www-data` (`sudo crontab -u www-data -e`):

```cron
* * * * * cd /var/www/a2pos/backend && php artisan schedule:run >> /dev/null 2>&1
```

---

## 7. Script Backup MySQL Harian Terkompresi

Simpan di `/usr/local/bin/a2pos-db-backup.sh` (`chmod 700`):

```bash
#!/usr/bin/env bash
set -euo pipefail

BACKUP_DIR="/var/backups/a2pos"
RETENTION_DAYS=14
TIMESTAMP=$(date +"%Y%m%d-%H%M%S")
DB_NAME="a2pos_prod"
DB_USER="a2pos_user"
DB_PASS="GANTI_PASSWORD_KUAT_DISINI"

mkdir -p "${BACKUP_DIR}"
mysqldump --single-transaction --quick --routines --triggers \
  -u "${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" | gzip -9 > "${BACKUP_DIR}/${DB_NAME}-${TIMESTAMP}.sql.gz"

# Hapus arsip lebih lama dari 14 hari
find "${BACKUP_DIR}" -type f -name "*.sql.gz" -mtime +${RETENTION_DAYS} -delete
```

Jadwalkan via root cron setiap pukul `02:30`:

```cron
30 2 * * * /usr/local/bin/a2pos-db-backup.sh >> /var/log/a2pos-backup.log 2>&1
```

---

## 8. Checklist Audit Keamanan Pra-Rilis

- [ ] `APP_ENV=production` dan `APP_DEBUG=false` pada `backend/.env`.
- [ ] `A2POS_LICENSE_ENFORCE=true` aktif di produksi.
- [ ] `A2POS_LICENSE_PRIVATE_KEY` **tidak ada** di `frontend/.env`, `frontend/dist/`, maupun Git.
- [ ] Izin file `backend/.env` adalah `600` (hanya dapat dibaca oleh `www-data`).
- [ ] HTTPS aktif penuh (TLS 1.2/1.3) dengan HSTS pada domain API dan PWA (syarat mutlak Service Worker, WebUSB, Web Serial, dan Kamera).
- [ ] Rate limiting aktif pada `POST /api/v1/auth/login`, `POST /api/v1/auth/verify-pin`, dan `POST /api/v1/licenses/activate` (`throttle:10,1`).
- [ ] Header keamanan (`X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`) terverifikasi via `curl -I https://api.domainanda.com/api/v1/app/version`.
- [ ] Akun `superadmin` default telah diganti kata sandinya menjadi password kuat unik.
- [ ] Backup MySQL otomatis berjalan dan sudah diuji restore pada database staging.
