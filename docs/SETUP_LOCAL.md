# Setup Tera

Laravel dan SvelteKit sekarang berada dalam satu root repository. `composer.json` dan `package.json` ada di root, source Svelte ada di `src/`, dan Laravel menyajikan hasil build dari `public/tera`.

## Lokal

Jalankan dari root repository:

```powershell
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
if (-not (Select-String -Path .env -Pattern '^APP_KEY=.+$' -Quiet)) { php artisan key:generate }
php artisan migrate
```

Terminal pertama:

```powershell
php artisan serve --host=127.0.0.1 --port=8100
```

Terminal kedua:

```powershell
npm.cmd install
npm.cmd run dev -- --host 127.0.0.1 --port 5180
```

Frontend memakai proxy Vite untuk API lokal. Untuk menyusun berkas produksi yang diletakkan di `public/tera`, jalankan `npm.cmd run build` dari root.

## aaPanel satu domain

1. Clone repository ke satu folder project.
2. Buat satu PHP Project dan set document root ke `<folder-project>/public`.
3. Pasang PHP 8.4+, Composer, Node.js 24+, npm, dan MySQL/MariaDB.
4. Dari root project, siapkan `.env` jika belum ada. Jangan menimpa `.env` yang sudah dipakai:

```bash
test -f .env || cp .env.example .env
```

5. Atur `.env`: domain pada `APP_URL`, database MySQL, `APP_ENV=staging`, `APP_DEBUG=false`, dan `DEMO_DATA_ALLOWED=true` untuk demo sintetis. Lalu jalankan dari root:

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
grep -q '^APP_KEY=base64:.\{20,\}$' .env || php artisan key:generate --force
php artisan migrate --force
```

Jalankan `php artisan db:seed --force` hanya untuk database baru yang memang akan diisi data simulasi. Seeder membangun ulang data simulasi.

Frontend dibuka pada `/`; Laravel menangani API dan sesi Sanctum pada domain yang sama. Tidak perlu proses Node terpisah setelah aset dibangun.

## File lokal

Simpan `.env`, `.env.local`, `database/database.sqlite`, `vendor/`, dan `node_modules/` hanya di mesin/environment masing-masing. Semuanya diabaikan Git.
