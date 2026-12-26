# Tera — KPI BKK Jateng

Prototype MVP untuk penilaian KPI kantor pusat, Korwil, dan cabang. Laravel menyediakan API dan sesi; SvelteKit dibangun sebagai aset statis ke `public/tera`. Keduanya berjalan pada satu domain dan satu project PHP aaPanel. Seluruh seed berisi data sintetis.

## Kebutuhan

- PHP 8.4.1 atau lebih baru, Composer, dan ekstensi PDO SQLite untuk development
- Node.js 24 LTS atau lebih baru dan npm
- MySQL/MariaDB untuk server aaPanel

## Jalankan lokal

Dari root repository di PowerShell:

```powershell
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
if (-not (Select-String -Path .env -Pattern '^APP_KEY=.+$' -Quiet)) { php artisan key:generate }
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8100
```

Buka terminal kedua di root repository:

```powershell
npm.cmd install
npm.cmd run dev -- --host 127.0.0.1 --port 5180
```

Buka `http://127.0.0.1:5180`. Vite meneruskan `/api` dan `/sanctum` ke Laravel di port 8100. `npm.cmd` dipakai jika PowerShell memblokir `npm.ps1`.

Seeder lokal membangun ulang data simulasi. Jalankan `php artisan db:seed` hanya pada database lokal kosong atau UAT terisolasi yang memang boleh direset.

## Deploy satu domain di aaPanel

Build frontend di komputer development sebelum push. Hasil `public/tera` ikut disimpan di Git supaya server tidak perlu menjalankan Node.js. Setelah clone atau pull repository, buat satu PHP Project dengan document root diarahkan ke folder `public` di dalam project. Gunakan PHP 8.4+, database MySQL/MariaDB, dan SSL untuk domain. Tidak perlu membuat Node.js Project.

Sebelum push perubahan frontend, dari root repository jalankan:

```bash
npm ci
npm run build
```

Pastikan `public/tera/index.html` terbentuk, lalu commit perubahan source bersama hasil build di `public/tera`.

Di terminal aaPanel, dari root hasil clone:

```bash
test -f .env || cp .env.example .env
# Atur APP_URL, kredensial MySQL, APP_ENV=staging, APP_DEBUG=false,
# dan DEMO_DATA_ALLOWED=true untuk demo sintetis sebelum melanjutkan.
composer install --no-dev --optimize-autoloader
test -s public/tera/index.html
grep -q '^APP_KEY=base64:.\{20,\}$' .env || php artisan key:generate --force
php artisan migrate --force
```

API demo hanya aktif di `local`, `testing`, atau `staging` dengan flag tersebut. Gunakan seed hanya saat database server masih kosong dan memang akan diisi data sintetis:

```bash
php artisan db:seed --force
```

Route Laravel `/` menampilkan `public/tera/index.html`, sedangkan `/api` dan `/sanctum` tetap ditangani Laravel pada domain yang sama.

## Referensi

- [Setup lokal dan aaPanel](docs/SETUP_LOCAL.md)
- [PRD](PRD.md)
- [Kontrak OpenAPI](docs/openapi.yaml)
- [Rencana seed sintetis](docs/demo_seed_plan.md)
