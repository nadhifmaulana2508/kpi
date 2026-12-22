# Kebutuhan API SSO dan SIMPEG untuk KPI Perbankan

Dokumen ini menjadi kontrak Bank API untuk integrasi KPI Tera. `POST /api/auth/login` dan `GET /api/auth/whoami` tetap memakai kontrak yang sudah ada. Contoh respons lokal yang dibagikan menunjukkan `GET /api/simpeg/jabatan` dan `GET /api/simpeg/pegawai/{id_peg}/atasan?as_of=...` sudah merespons sukses; bagian berikut mencatat bentuk data serta query rujukannya.

## Lingkup integrasi

Aplikasi KPI memerlukan dua hal:

1. Login SSO pegawai dan profil pegawai yang sudah terverifikasi.
2. Data organisasi SIMPEG untuk memetakan jabatan, unit, pemegang jabatan aktif, dan hirarki atasan.

Base URL development yang disampaikan: https://devsso.bkkjateng.co.id

Kredensial aplikasi seperti APP dan X-App-Token disimpan di backend aplikasi. Token pegawai hasil login hanya dipakai untuk sesi pegawai dan mengambil profil; jangan dicatat di dokumen atau repository.

## Status API SSO/SIMPEG untuk Tera

Status berikut berdasarkan kondisi Bank API dan contoh respons lokal yang dibagikan.

| Status | Endpoint | Kegunaan / tindak lanjut |
| --- | --- | --- |
| **Sudah ada — dipertahankan** | `POST /api/auth/login` | Login SSO dengan `id_peg`, `password`, dan `type` (`dev`/`prod`); mengembalikan token. Tidak perlu diubah untuk penambahan API SIMPEG. |
| **Sudah ada — dipertahankan** | `GET /api/auth/whoami` | Membaca profil dari token login; `employee_id` harus sama dengan `id_peg` SIMPEG. Tidak perlu diubah untuk penambahan API SIMPEG. |
| **Tersedia — respons 200 dibagikan** | `GET /api/simpeg/jabatan?page=1&per_page=200` | Katalog read-only termasuk posisi kosong. Respons memakai `data` sebagai array dan `meta` di level teratas untuk pagination. Dipakai admin mengatur indikator per `kode_jabatan`. |
| **Tersedia — respons 200 dibagikan; perlu uji kasus** | `GET /api/simpeg/pegawai/{id_peg}/atasan?as_of=YYYY-MM-DD` | Mengembalikan penempatan dan rantai atasan pada tanggal `as_of`. Perlu uji mutasi historis, Kankas → KC, dan Kepala Cabang → Kanwil sebelum alur penilai dianggap lengkap. |
| **API baru — opsional** | `GET /api/simpeg/unit-kerja` | Katalog unit terpisah jika dibutuhkan untuk tampilan/filter admin. Tidak wajib untuk alur inti karena endpoint jabatan dan lookup `as_of` sudah memuat unit terkait. |

Endpoint SIMPEG menggunakan autentikasi server-to-server dengan header `App` dan `X-App-Token`. Endpoint login dan whoami tetap menggunakan autentikasi serta kontrak yang sudah berjalan. API daftar pegawai aktif atau direktori lain tidak menjadi prasyarat integrasi Tera.

## Aturan siklus penilaian KPI

Satu periode KPI berlangsung selama tiga bulan berturut-turut. Tanggal mulai dan akhir periode ditentukan saat admin membuka siklus; periode tidak harus mengikuti batas triwulan kalender. Contohnya, periode 1 Juni–31 Agustus adalah satu siklus KPI.

Untuk setiap siklus, Tera mengaitkan indikator, target, dan bobot ke `kode_jabatan`. Admin dapat mengatur paket indikator berbeda untuk jabatan DPK dan jabatan IT. Total bobot indikator dalam satu paket harus 100%. Versi paket untuk setiap jabatan disimpan saat siklus dibuka; perubahan konfigurasi berikutnya berlaku untuk siklus mendatang dan tidak mengubah paket periode yang sedang berjalan.

Penempatan dan rantai atasan ditentukan pada tanggal mulai siklus (`as_of = tanggal_mulai_periode`). Tera memakai satu tanggal efektif yang sama untuk jabatan pegawai, unit kerja, dan semua tingkat atasannya. Dengan aturan ini, pegawai yang berada di DPK pada awal periode Juni–Agustus memakai paket KPI DPK dan rantai atasan DPK untuk siklus tersebut. Jika pindah ke IT setelah siklus itu, siklus berikutnya memakai penempatan, rantai atasan, dan paket KPI IT yang berlaku pada tanggal mulai siklus berikutnya.

Sebagai aturan dasar, mutasi yang efektif setelah tanggal mulai siklus diterapkan pada siklus berikutnya; penilaian prorata di tengah siklus berada di luar kontrak ini. Tera perlu menyimpan snapshot penempatan dan penilai untuk setiap kontrak/periode agar perubahan SIMPEG setelah siklus dimulai tidak mengubah hasil atau alur penilaian periode tersebut.

Karena itu, lookup penempatan dan rantai atasan baru perlu mendukung tanggal efektif `as_of`; daftar pegawai terkini tidak menjadi sumber untuk siklus KPI historis.

## 1. Login SSO otomatis

Endpoint yang sudah dicoba:

- POST /api/auth/login menerima id_peg dan password, lalu mengembalikan token.
- GET /api/auth/whoami menerima token Bearer dan mengembalikan profil pegawai.

Endpoint login tersebut bisa dipakai untuk pengujian API, tetapi masih meminta aplikasi menerima password pegawai. Untuk login SSO otomatis dari browser, mohon informasikan atau sediakan salah satu mekanisme berikut:

### Pilihan yang disarankan: OpenID Connect

Mohon berikan alamat issuer/discovery, biasanya tersedia di:

- /.well-known/openid-configuration

Aplikasi memerlukan authorization endpoint, token endpoint, JWKS/public key untuk validasi token, dan userinfo endpoint atau klaim identitas pada ID token. Logout endpoint boleh disediakan bila didukung.

Tim bank juga perlu mendaftarkan callback URL aplikasi dan memberikan client_id, scope, serta metode autentikasi client yang digunakan. Alur harus mendukung state dan nonce; PKCE disarankan.

### Jika SSO menggunakan API khusus

Mohon berikan:

- URL untuk mengarahkan pegawai ke halaman login SSO.
- Callback URL yang perlu didaftarkan.
- Endpoint backend untuk menukar authorization code sekali pakai menjadi token.
- Cara memvalidasi token serta masa berlakunya.
- Endpoint profil seperti whoami/userinfo yang menerima token Bearer.

Jangan meminta aplikasi menyimpan password SSO pegawai di browser atau database KPI.

## 2. Data profil dari whoami/userinfo

Gunakan profil whoami yang ada tanpa mengubah kontraknya. `employee_id` harus stabil dan sama dengan `id_peg` di SIMPEG; field ini satu-satunya nilai whoami yang wajib untuk memanggil endpoint lookup. Field profil lain dapat dipakai untuk tampilan saja, bukan untuk menentukan jabatan atau atasan periode lampau:

| Field | Kegunaan |
| --- | --- |
| employee_id | Kunci pemetaan akun SSO ke pegawai KPI; wajib dan unik |
| full_name | Nama pegawai untuk tampilan |
| job_position | Jabatan terkini untuk tampilan; bukan sumber jabatan historis |
| unit_kerja | Unit terkini untuk tampilan; bukan sumber penempatan historis |
| branch_name | Kantor/cabang terkini untuk tampilan |
| level | Tingkat jabatan terkini untuk tampilan |
| group_jabatan | Kelompok jabatan terkini untuk tampilan |
| email | Opsional |
| kode | Opsional; tidak diperlukan untuk lookup bila `employee_id` tersedia |

Gunakan respons whoami yang sudah ada tanpa perubahan. `employee_id` menjadi sumber `id_peg` untuk memanggil endpoint SIMPEG baru; kode jabatan, unit, dan rantai atasan diambil dari respons endpoint SIMPEG berdasarkan tanggal siklus.

## 3. Direktori organisasi SIMPEG

Admin perlu bisa memilih seluruh jabatan Kantor Pusat, Kantor Wilayah, dan Kantor Cabang saat mengatur indikator, termasuk jabatan yang belum memiliki pegawai. SIMPEG tetap menjadi sumber data master jabatan; Bank API menyediakannya melalui endpoint katalog baru. Tera hanya memerlukan `kode_jabatan` yang stabil sebagai kunci untuk mengaitkan pegawai/penempatan dan konfigurasi indikator KPI. Jika katalog di-cache untuk tampilan, cache dapat diperbarui dari Bank API.

Endpoint katalog dan lookup berikut sudah memiliki contoh respons lokal. Query di bawah menjadi rujukan implementasi; bentuk respons sukses yang dibagikan dicatat pada tiap kontrak.

### A. Master jabatan

Contoh: `GET /api/simpeg/jabatan`. Endpoint ini dibaca sebagai katalog untuk pilihan admin; tidak perlu menyediakan operasi tulis dari Tera.

Field minimal:

- kode_jabatan
- nama_jabatan
- nama_unit_kerja
- level
- lingkup
- group_jabatan
- kuota
- parent_kode_jabatan

parent_kode_jabatan harus menunjuk ke kode jabatan atasan langsung sesuai struktur SIMPEG. Sertakan semua jabatan, termasuk yang kosong. Kode jabatan harus stabil dan tidak bergantung pada nama jabatan.

Respons aktual yang dibagikan berbentuk `status`, `message`, `data` (array jabatan), dan `meta` di level teratas. Metadata pagination mencakup `page`, `per_page`, `total`, `total_pages`, `has_more`, dan `updated_since`.

```json
{
  "status": 200,
  "message": "OK",
  "data": [
    {
      "kode_jabatan": "1",
      "nama_jabatan": "Komisaris Utama",
      "nama_unit_kerja": "Dewan Komisaris dan Direksi",
      "level": "Dewan Komisaris dan Direksi",
      "lingkup": "KP",
      "group_jabatan": "PE",
      "kuota": 1,
      "parent_kode_jabatan": null
    }
  ],
  "meta": {
    "page": 1,
    "per_page": 200,
    "total": 109,
    "total_pages": 1,
    "has_more": false,
    "updated_since": null
  }
}
```

### B. Identitas pegawai untuk lookup

Tera memperoleh `id_peg` dari profil whoami. Bank API tidak perlu menambahkan atau mengubah endpoint daftar pegawai untuk menemukan peserta KPI; Tera meminta penempatan dan rantai atasan pegawai tersebut melalui lookup baru berdasarkan tanggal efektif.

### C. Penempatan historis untuk siklus KPI

Kebutuhan riwayat penempatan dipenuhi oleh `GET /api/simpeg/pegawai/{id_peg}/atasan?as_of=YYYY-MM-DD` di bagian berikut. Endpoint terpisah `GET /api/simpeg/penempatan` boleh ditambahkan bila bermanfaat untuk sinkronisasi massal, tetapi tidak wajib untuk integrasi awal Tera.

Pada kontrak endpoint baru ini, `id_jab` adalah ID record penempatan; `kode_jabatan` adalah kunci master jabatan yang dipakai Tera untuk mengaitkan paket KPI. Penempatan yang berlaku pada `as_of` memenuhi `tmt_jabatan <= as_of` dan (`sampai_tgl` kosong atau `sampai_tgl >= as_of`); kedua batas tanggal inklusif. SIMPEG mengembalikan paling banyak satu penempatan utama untuk pegawai pada tanggal tersebut atau melaporkan konflik data, bukan memilih salah satunya diam-diam.

### D. Master unit kerja (opsional)

Jika admin membutuhkan katalog unit terpisah, tambahkan `GET /api/simpeg/unit-kerja` sebagai endpoint baru. Tidak perlu menambah field ke API yang sudah ada. Untuk alur inti KPI, cukup sertakan identitas unit pada master jabatan dan lookup rantai atasan.

Field minimal:

- kode_unit
- nama_unit
- jenis_unit, misalnya PUSAT, KANWIL, atau KC
- kode_cabang bila unit berada di bawah cabang
- parent_kode_unit
- updated_at

Struktur parent unit diperlukan karena jabatan yang sama dapat muncul di banyak cabang atau wilayah. Endpoint ini opsional; data unit untuk kebutuhan per pegawai wajib tersedia pada respons lookup `as_of`. `tb_kantor` yang terlihat belum memiliki kolom parent kantor; relasi Kankas–KC dapat diturunkan dari `kode_cabang`, sedangkan relasi KC–KW perlu memakai pemetaan sementara di bawah atau tabel `tb_kantor_hirarki`.

### Hirarki atasan untuk alur penilaian

Untuk siklus KPI, Tera menyimpan penempatan efektif dan rantai atasan pada snapshot periode, lalu menentukan slot penilai dari rantai tersebut.

`GET /api/simpeg/pegawai/{id_peg}/atasan?as_of=YYYY-MM-DD` mengembalikan penempatan pegawai dan rantai atasan pada tanggal yang diminta. Parameter `as_of` wajib untuk kebutuhan KPI; jangan menggantinya dengan tanggal hari ini saat parameter tidak dikirim. Setiap item rantai memuat sekurangnya `id_peg`, nama, ID penempatan, `atasan_id_peg`, `kode_jabatan`, `nama_jabatan`, `group_jabatan`, level jabatan, `kode_kantor_detail`, `kode_cabang`, `nama_kantor`, level kantor, serta tanggal mulai dan akhir penempatan. Jika Tera membutuhkan nama field generik, `kode_unit` dapat menjadi alias `kode_kantor_detail` dan `nama_unit` alias `nama_kantor`.

Rantai harus mengikuti pelaporan aktual pada tanggal itu dan dapat melintasi unit. Pada akun uji yang dibagikan, `lingkup = 'KP'` dan rantai ke Kantor Pusat memang sesuai; `kode_kantor_detail` menunjukkan kantor KC sebagai lokasi penempatan. Bug pada sistem absensi adalah isu terpisah. Jangan mengalihkan semua pegawai ke penilai cabang hanya berdasarkan `level_kantor`. Untuk pegawai di Kantor Kas (`tb_kantor.level = 'KK'`) dengan jalur jabatan lingkup KC, kantor induknya adalah kantor cabang (`level = 'KC'`) dengan `kode_cabang` yang sama; penilai dicari di penempatan kantor cabang tersebut.

#### Kontrak endpoint rantai atasan

Request:

```http
GET /api/simpeg/pegawai/102-119/atasan?as_of=2026-06-01
App: <kode aplikasi terdaftar>
X-App-Token: <token aplikasi>
Accept: application/json
```

`as_of` wajib untuk penilaian KPI dan menentukan penempatan serta rantai atasan yang berlaku pada tanggal itu. Tera mengirim tanggal mulai siklus; untuk siklus 1 Juni–31 Agustus 2026, nilainya `2026-06-01`. Pada struktur yang terlihat, `tb_pegawai.status_aktif` dan `tb_jabatan.status_jab` adalah status saat ini, bukan riwayat status per tanggal. API boleh mengembalikannya sebagai `status_aktif_saat_ini` dan `status_jab_saat_ini`, tetapi jangan memakainya untuk menyaring penempatan historis; gunakan rentang tanggal penempatan.

Respons sukses mengembalikan seluruh rantai dari atasan langsung ke atas. Contoh berikut menunjukkan seorang staf TI pusat yang melapor melalui Kepala Sub Bidang ke Kepala Bidang, lalu Kepala Divisi:

Nilai ID, kode jabatan, dan unit dalam contoh ini sintetis; gunakan nilai resmi dari master SIMPEG.

```json
{
  "status": 200,
  "message": "OK",
  "data": {
    "as_of": "2026-06-01",
    "pegawai": {
      "id_peg": "102-119",
      "nama": "Pegawai Contoh",
      "status_aktif_saat_ini": "1",
      "penempatan_efektif": {
        "id_jab": "ASG-STAFF-IT-001",
        "id_peg": "102-119",
        "kode_jabatan": "STAFF-IT",
        "nama_jabatan": "Staf TI",
        "group_jabatan": "Staf",
        "level": "Staf",
        "lingkup": "KP",
        "parent_kode_jabatan": "KASUBBID-IT",
        "kode_unit": "000000",
        "nama_unit": "Kantor Pusat",
        "kode_kantor_detail": "000000",
        "kode_cabang": "000",
        "nama_kantor": "Kantor Pusat",
        "level_kantor": "KP",
        "atasan_id_peg": "102-120",
        "tmt_jabatan": "2026-01-01",
        "sampai_tgl": null,
        "status_jab_saat_ini": "Aktif"
      }
    },
    "rantai_atasan": [
      {
        "urutan": 1,
        "id_peg": "102-120",
        "id_jab": "ASG-KASUBBID-IT-001",
        "nama": "Kepala Sub Bidang TI",
        "status_aktif_saat_ini": "1",
        "kode_jabatan": "KASUBBID-IT",
        "nama_jabatan": "Kepala Sub Bidang TI",
        "group_jabatan": "PS",
        "level": "Kepala Sub Bidang",
        "lingkup": "KP",
        "parent_kode_jabatan": "KABID-IT",
        "kode_unit": "000000",
        "nama_unit": "Kantor Pusat",
        "kode_kantor_detail": "000000",
        "kode_cabang": "000",
        "nama_kantor": "Kantor Pusat",
        "level_kantor": "KP",
        "atasan_id_peg": "102-121",
        "tmt_jabatan": "2026-01-01",
        "sampai_tgl": null,
        "status_jab_saat_ini": "Aktif"
      },
      {
        "urutan": 2,
        "id_peg": "102-121",
        "id_jab": "ASG-KABID-IT-001",
        "nama": "Kepala Bidang TI",
        "status_aktif_saat_ini": "1",
        "kode_jabatan": "KABID-IT",
        "nama_jabatan": "Kepala Bidang TI",
        "group_jabatan": "PS",
        "level": "Kepala Bidang",
        "lingkup": "KP",
        "parent_kode_jabatan": "KADIV-IT",
        "kode_unit": "000000",
        "nama_unit": "Kantor Pusat",
        "kode_kantor_detail": "000000",
        "kode_cabang": "000",
        "nama_kantor": "Kantor Pusat",
        "level_kantor": "KP",
        "atasan_id_peg": "102-122",
        "tmt_jabatan": "2026-01-01",
        "sampai_tgl": null,
        "status_jab_saat_ini": "Aktif"
      },
      {
        "urutan": 3,
        "id_peg": "102-122",
        "id_jab": "ASG-KADIV-IT-001",
        "nama": "Kepala Divisi TI",
        "status_aktif_saat_ini": "1",
        "kode_jabatan": "KADIV-IT",
        "nama_jabatan": "Kepala Divisi TI",
        "group_jabatan": "PE",
        "level": "Kepala Divisi",
        "lingkup": "KP",
        "parent_kode_jabatan": "DIR-OPS",
        "kode_unit": "000000",
        "nama_unit": "Kantor Pusat",
        "kode_kantor_detail": "000000",
        "kode_cabang": "000",
        "nama_kantor": "Kantor Pusat",
        "level_kantor": "KP",
        "atasan_id_peg": null,
        "tmt_jabatan": "2026-01-01",
        "sampai_tgl": null,
        "status_jab_saat_ini": "Aktif"
      }
    ],
    "updated_at": "2026-06-01T08:00:00+07:00"
  }
}
```

Tera menerapkan aturan penilaian pada rantai tersebut: untuk Staf/Kepala Sub Bidang, penilai pertama adalah atasan terdekat dengan `level=Kepala Bidang` dan `group_jabatan=PS`; penilai kedua adalah atasan terdekat dengan `group_jabatan=PE`. Pada contoh di atas, Kepala Bidang TI menjadi penilai pertama dan Kepala Divisi TI menjadi penilai kedua. Bank API mengembalikan fakta organisasi yang berlaku pada `as_of`; penentuan slot P1/P2 tetap menjadi aturan KPI di Tera.

Untuk akun uji tersebut, P1 adalah atasan terdekat dengan jabatan Kepala Bidang (urutan 2) dan P2 adalah atasan terdekat kelompok PE (urutan 3). Entri setelahnya adalah hierarki lanjutan; Tera tidak menganggap semua entri sebagai slot penilai.

Jika jabatan perantara kosong, rantai atasan harus tetap berlanjut ke atasan aktif berikutnya. Jangan memutus rantai hanya karena posisi di antaranya belum memiliki pegawai.

Respons error yang diperlukan: `404` bila pegawai atau penempatan pada tanggal `as_of` tidak ditemukan, `409` bila ada lebih dari satu penempatan utama yang berlaku pada tanggal itu, `422` bila `as_of` tidak valid, dan `503` bila data SIMPEG tidak tersedia. ID dan kode harus tetap bertipe string.

### Contoh query MySQL/MariaDB untuk Bank API

Query berikut adalah template baca-saja berdasarkan kolom yang tampak pada screenshot. Nama tipe/kolom perlu dicocokkan lagi dengan database Bank sebelum implementasi. Semua parameter request wajib dikirim sebagai bind parameter (`:id_peg`, `:as_of_start`, `:as_of_end`, dan seterusnya), jangan ditempel langsung ke string SQL. Bind `:as_of_start` dan `:as_of_end` dengan tanggal `as_of` yang sama.

| Tabel | Peran pada endpoint |
| --- | --- |
| `tb_master_jabatan` | Master posisi, termasuk `kode_jabatan`, `group_jabatan`, `lingkup`, kuota, dan parent posisi. |
| `tb_jabatan` | Riwayat penempatan pegawai, termasuk `id_peg`, `kode_jabatan`, `unit_kerja`, dan tanggal efektif. Pada data yang ditunjukkan, `unit_kerja` berisi `kode_kantor_detail`. |
| `tb_pegawai` | Identitas pegawai (`id_peg`, `nama`) dan status kepegawaian saat ini (`status_aktif`). |
| `tb_kantor` | Nama dan tingkat kantor serta relasi awal lewat `kode_kantor_detail`, `kode_cabang`, dan `level`. |

#### 1. Master jabatan — `GET /api/simpeg/jabatan`

Ambil langsung dari `tb_master_jabatan` supaya jabatan yang belum punya pegawai tetap ikut:

```sql
SELECT
    CAST(mj.kode_jabatan AS CHAR) AS kode_jabatan,
    mj.nama_jabatan,
    mj.nama_unit_kerja,
    mj.level,
    mj.lingkup,
    mj.group_jabatan,
    mj.kuota,
    CAST(mj.parent_kode_jabatan AS CHAR) AS parent_kode_jabatan
FROM tb_master_jabatan AS mj
ORDER BY mj.kode_jabatan;
```

#### 2. Penempatan pegawai pada tanggal siklus

`tb_jabatan` adalah tabel riwayat penempatan: `id_jab` adalah ID penempatan, `kode_jabatan` mengarah ke master jabatan, dan `unit_kerja` mengarah ke `tb_kantor.kode_kantor_detail`.

```sql
SELECT
    CAST(j.id_jab AS CHAR) AS id_jab,
    CAST(j.id_peg AS CHAR) AS id_peg,
    p.nama,
    CAST(p.status_aktif AS CHAR) AS status_aktif_saat_ini,
    CAST(j.kode_jabatan AS CHAR) AS kode_jabatan,
    COALESCE(NULLIF(mj.nama_jabatan, ''), j.jabatan) AS nama_jabatan,
    mj.group_jabatan,
    mj.level AS level_jabatan,
    mj.lingkup,
    CAST(k.kode_kantor_detail AS CHAR) AS kode_kantor_detail,
    CAST(k.kode_cabang AS CHAR) AS kode_cabang,
    k.nama_kantor,
    k.level AS level_kantor,
    j.tmt_jabatan,
    CASE
        WHEN j.sampai_tgl IS NULL OR j.sampai_tgl = '0000-00-00' THEN NULL
        ELSE j.sampai_tgl
    END AS sampai_tgl,
    j.status_jab AS status_jab_saat_ini
FROM tb_jabatan AS j
JOIN tb_pegawai AS p
    ON p.id_peg = j.id_peg
LEFT JOIN tb_master_jabatan AS mj
    ON mj.kode_jabatan = j.kode_jabatan
LEFT JOIN tb_kantor AS k
    ON k.kode_kantor_detail = j.unit_kerja
WHERE j.id_peg = :id_peg
  AND j.tmt_jabatan <= :as_of_start
  AND (
      j.sampai_tgl IS NULL
      OR j.sampai_tgl = '0000-00-00'
      OR j.sampai_tgl >= :as_of_end
  )
ORDER BY j.tmt_jabatan DESC, j.id_jab DESC
LIMIT 2;
```

Gunakan `LIMIT 2` untuk mendeteksi data ganda: nol hasil berarti `404`, satu hasil berarti penempatan ditemukan, dan dua hasil berarti ada konflik penempatan (`409`). Nilai `sampai_tgl = '0000-00-00'` diperlakukan sebagai tanpa tanggal akhir dan dikirim ke Tera sebagai `null`. Jangan menyaring query historis dengan `status_jab` atau `status_aktif`: keduanya menggambarkan status saat ini. Dari data yang diberikan, `tb_pegawai.status_aktif = 1` berarti pegawai aktif dan `3` berarti sudah bukan pegawai; pegawai dengan status `3` sekarang tetap dapat memiliki penempatan yang sah pada periode lampau.

#### 3. Kankas menuju kantor cabang

Untuk penempatan di kantor dengan `tb_kantor.level = 'KK'`, cari kantor induk di cabang yang sama. `kode_kantor_detail` Kankas berbeda dengan kantor cabang, jadi pencocokan dilakukan melalui `kode_cabang`:

```sql
SELECT
    CAST(kk.kode_kantor_detail AS CHAR) AS kode_kantor_kankas,
    CAST(kk.kode_cabang AS CHAR) AS kode_cabang,
    kk.nama_kantor AS nama_kankas,
    CAST(kc.kode_kantor_detail AS CHAR) AS kode_kantor_cabang,
    kc.nama_kantor AS nama_cabang
FROM tb_kantor AS kk
JOIN tb_kantor AS kc
    ON kc.kode_cabang = kk.kode_cabang
   AND kc.level = 'KC'
WHERE kk.kode_kantor_detail = :kode_kantor_detail
  AND kk.level = 'KK'
LIMIT 2;
```

Saat mencari pemegang jabatan induk untuk pegawai Kankas, batasi penempatan atasan ke kantor hasil query ini (`tb_kantor.level = 'KC'` dan `tb_kantor.kode_cabang = :kode_cabang`), lalu tetap cocokkan `kode_jabatan` induknya dari `tb_master_jabatan.parent_kode_jabatan`. Jika jabatan induk kosong, lanjutkan ke parent berikutnya.

#### 4. Cari pemegang jabatan atasan di kantor induk

Ambil parent position dari master jabatan. Jika parent position kosong, ulangi untuk parent position tersebut sampai menemukan pemegang jabatan atau mencapai posisi teratas:

```sql
SELECT CAST(mj.parent_kode_jabatan AS CHAR) AS kode_jabatan_atasan
FROM tb_master_jabatan AS mj
WHERE mj.kode_jabatan = :kode_jabatan_sekarang;
```

Lalu jalankan query berikut dengan kantor induk hasil resolusi struktur kantor. Untuk Kankas, `:kode_kantor_target` adalah `kode_kantor_cabang` dari query sebelumnya. Untuk posisi di KC yang dinilai KW, nilainya adalah kode kantor KW dari pemetaan berikut.

```sql
SELECT
    CAST(j.id_jab AS CHAR) AS id_jab,
    CAST(j.id_peg AS CHAR) AS id_peg,
    p.nama,
    CAST(p.status_aktif AS CHAR) AS status_aktif_saat_ini,
    CAST(j.kode_jabatan AS CHAR) AS kode_jabatan,
    COALESCE(NULLIF(mj.nama_jabatan, ''), j.jabatan) AS nama_jabatan,
    mj.group_jabatan,
    mj.level AS level_jabatan,
    CAST(k.kode_kantor_detail AS CHAR) AS kode_kantor_detail,
    CAST(k.kode_cabang AS CHAR) AS kode_cabang,
    k.nama_kantor,
    k.level AS level_kantor,
    j.tmt_jabatan,
    CASE
        WHEN j.sampai_tgl IS NULL OR j.sampai_tgl = '0000-00-00' THEN NULL
        ELSE j.sampai_tgl
    END AS sampai_tgl
FROM tb_jabatan AS j
JOIN tb_pegawai AS p
    ON p.id_peg = j.id_peg
JOIN tb_master_jabatan AS mj
    ON mj.kode_jabatan = j.kode_jabatan
JOIN tb_kantor AS k
    ON k.kode_kantor_detail = j.unit_kerja
WHERE j.kode_jabatan = :kode_jabatan_atasan
  AND k.kode_kantor_detail = :kode_kantor_target
  AND j.tmt_jabatan <= :as_of_start
  AND (
      j.sampai_tgl IS NULL
      OR j.sampai_tgl = '0000-00-00'
      OR j.sampai_tgl >= :as_of_end
  )
ORDER BY j.tmt_jabatan DESC, j.id_jab DESC
LIMIT 2;
```

Jika tidak ada pemegang untuk satu kode jabatan, teruskan traversal ke `parent_kode_jabatan` berikutnya agar jabatan kosong bisa dilewati. Jika ada lebih dari satu penempatan pada kantor dan tanggal yang sama, tangani sebagai konflik data; jangan memilih pegawai secara diam-diam.

#### 5. Pemetaan kantor cabang ke Kanwil

Kolom yang terlihat di `tb_kantor` belum menyimpan relasi cabang ke Kanwil. Untuk data saat ini, pemetaan sementara berdasarkan `kode_cabang` adalah:

| Rentang `kode_cabang` | Kanwil | `kode_kantor_detail` Kanwil |
| --- | --- | --- |
| `001`–`007` | Semarang | `000001` |
| `008`–`014` | Solo Raya | `000002` |
| `015`–`021` | Banyumas | `000003` |
| `022`–`028` | Pekalongan | `000004` |

Contoh SQL sementara untuk menentukan kantor Kanwil dari kode cabang:

```sql
SELECT
    CAST(k.kode_kantor_detail AS CHAR) AS kode_kantor_detail,
    CAST(k.kode_cabang AS CHAR) AS kode_cabang,
    CASE
        WHEN CAST(k.kode_cabang AS UNSIGNED) BETWEEN 1 AND 7 THEN '000001'
        WHEN CAST(k.kode_cabang AS UNSIGNED) BETWEEN 8 AND 14 THEN '000002'
        WHEN CAST(k.kode_cabang AS UNSIGNED) BETWEEN 15 AND 21 THEN '000003'
        WHEN CAST(k.kode_cabang AS UNSIGNED) BETWEEN 22 AND 28 THEN '000004'
        ELSE NULL
    END AS kode_kantor_kanwil
FROM tb_kantor AS k
WHERE k.kode_kantor_detail = :kode_kantor_detail
  AND k.level = 'KC';
```

Gunakan hasil `kode_kantor_kanwil` untuk mencari pemegang jabatan parent pada penempatan yang unit kerjanya sama dengan kantor Kanwil tersebut. CASE ini hanya pemetaan sementara untuk empat Kanwil saat ini. Karena Kanwil baru akan ditambahkan, solusi jangka panjang yang disarankan adalah tabel baru `tb_kantor_hirarki` dengan `id_hirarki`, `kode_kantor_detail`, `parent_kode_kantor_detail`, `tmt_berlaku`, dan `sampai_tgl`; tabel ini tidak mengubah API atau tabel lama.

Setelah tabel relasi tersedia, lookup kantor induk berdasarkan tanggal dapat menggunakan:

```sql
SELECT
    CAST(h.parent_kode_kantor_detail AS CHAR) AS parent_kode_kantor_detail
FROM tb_kantor_hirarki AS h
WHERE h.kode_kantor_detail = :kode_kantor_detail
  AND h.tmt_berlaku <= :as_of_start
  AND (
      h.sampai_tgl IS NULL
      OR h.sampai_tgl = '0000-00-00'
      OR h.sampai_tgl >= :as_of_end
  )
ORDER BY h.tmt_berlaku DESC, h.id_hirarki DESC
LIMIT 2;
```

Dengan tabel tersebut, relasi KC → KW dapat berubah dan tetap dapat dicari untuk periode historis. Relasi Kankas → KC tetap bisa diperoleh langsung dari `kode_cabang` yang sama.

Query di atas hanya memilih data; implementasi Laravel dapat menjalankannya dengan `DB::select($sql, $bindings)` agar nilai route dan query selalu ter-bind.

## 4. Aturan alur penilai saat ini

KPI indikator tetap dipetakan berdasarkan `kode_jabatan`; aturan berikut menentukan siapa yang menilai. Baris Kepala Cabang, Kepala Kantor Wilayah, dan Kepala Divisi adalah jalur penilaian untuk kelompok PE.

| Jabatan pegawai yang dinilai | Penilai 1 | Penilai 2 |
| --- | --- | --- |
| Staf | Atasan terdekat dengan level Kepala Bidang dan group jabatan PS | Atasan terdekat dengan group jabatan PE |
| Kepala Sub Bidang | Atasan terdekat dengan level Kepala Bidang dan group jabatan PS | Atasan terdekat dengan group jabatan PE |
| Kepala Bidang | Kepala Divisi | Tidak ada |
| Kepala Cabang (PE) | Kepala Kantor Wilayah | Tidak ada |
| Kepala Kantor Wilayah (PE) | Jajaran Direksi | Tidak ada |
| Kepala Divisi (PE) | Jajaran Direksi | Tidak ada |

Untuk tiga jabatan kelompok PE pada tabel, hanya ada satu penilai; Tera tidak membuat slot penilai kedua. PE juga dapat menjadi penilai kedua bagi Staf/Kepala Sub Bidang sesuai rantai atasan.

### Jika slot penilai kosong

Slot P1 dan P2 boleh kosong secara terpisah:

- Jika P2 (Kepala Divisi/PE pada aturan Staf) kosong, kontrak cukup melewati P1; setelah P1 menyetujui, penilaian selesai.
- Jika P1 (Kepala Bidang/PS pada aturan Staf) kosong tetapi P2 tersedia, kirim langsung ke P2 tanpa menunggu P1. Slotnya tetap dicatat sebagai P2.
- Jika keduanya kosong, jangan memilih atasan lain di luar aturan secara otomatis; tandai agar ditindaklanjuti admin.

Untuk jabatan PE di tabel yang memang hanya memiliki satu penilai, P2 tidak dibuat. API rantai atasan mengembalikan pemegang jabatan yang berlaku pada tanggal `as_of`; slot penilai yang tidak memiliki pemegang pada tanggal itu dibiarkan kosong.

Agar alur tersebut bisa ditentukan dengan benar, API perlu memberikan rantai atasan aktual beserta pegawai yang mengisi setiap posisi pada tanggal `as_of`: employee_id, kode_jabatan, nama_jabatan, group_jabatan, level, kode_unit, dan nama unit. Jabatan antara yang tidak termasuk penilai pada tabel harus dapat dilewati. Jika penilai yang diwajibkan tidak memiliki pemegang pada tanggal itu, kirimkan kondisi kosong; aplikasi akan menandainya untuk tindak lanjut admin, bukan memilih orang secara diam-diam.

parent_kode_jabatan saja belum cukup untuk memastikan Kepala Cabang dinilai Kepala Kantor Wilayah. Pada contoh data master, jabatan Kepala Cabang dan Kepala Kantor Wilayah sama-sama dapat memiliki parent Direktur Utama. Mohon API menyediakan relasi pelaporan aktual yang mempertimbangkan penempatan dan hirarki unit, atau langsung mengembalikan rantai atasan aktif per pegawai.

## 5. Ketentuan teknis

- Pertahankan semua ID dan kode sebagai string agar format dan nol di depan tidak hilang.
- Sediakan pagination untuk endpoint katalog baru jika daftar besar.
- Sediakan filter perubahan, misalnya `updated_since`, hanya pada endpoint katalog baru bila diperlukan untuk sinkronisasi berkala.
- Sertakan waktu pembaruan data, misalnya updated_at.
- Jelaskan autentikasi server-to-server, masa berlaku token, batas request, dan format error.
- Untuk sinkronisasi direktori, gunakan kredensial aplikasi/server, bukan password pegawai.
- Respons boleh memakai format API yang sudah ada, misalnya status, message, dan data.
- API direktori bersifat read-only untuk aplikasi KPI.

## Bentuk data katalog gabungan (opsional)

Contoh ini hanya alternatif bila Bank API memilih menyediakan satu endpoint sinkronisasi gabungan. Endpoint gabungan ini tidak wajib; kebutuhan inti Tera cukup dipenuhi oleh API master jabatan dan lookup rantai atasan per pegawai dengan `as_of`.

    {
      "status": 200,
      "message": "OK",
      "data": {
        "updated_at": "2026-11-23T10:00:00+07:00",
        "positions": [
          {
            "kode_jabatan": "79",
            "nama_jabatan": "Kepala Kantor Wilayah",
            "nama_unit_kerja": "Area Kantor Wilayah",
            "level": "Kepala Kantor Wilayah",
            "lingkup": "KANWIL",
            "group_jabatan": "PE",
            "kuota": 4,
            "parent_kode_jabatan": "4"
          }
        ],
        "employees": [
          {
            "id_peg": "ID-PEGAWAI",
            "nama": "Nama Pegawai",
            "status_aktif_saat_ini": "1"
          }
        ],
        "assignments": [
          {
            "id_jab": "ID-PENEMPATAN",
            "id_peg": "ID-PEGAWAI",
            "kode_jabatan": "79",
            "kode_unit": "KODE-UNIT",
            "atasan_id_peg": "ID-ATASAN",
            "tmt_jabatan": "2026-01-01",
            "sampai_tgl": null,
            "status_jab": "Aktif"
          }
        ],
        "units": [
          {
            "kode_unit": "KODE-UNIT",
            "nama_unit": "Nama Unit",
            "jenis_unit": "KANWIL",
            "parent_kode_unit": null,
            "updated_at": "2026-11-23T10:00:00+07:00"
          }
        ]
      }
    }

## Ringkasan status dan integrasi Tera

- Pertahankan `POST /api/auth/login` dan `GET /api/auth/whoami` beserta kontrak respons yang sekarang.
- `GET /api/simpeg/jabatan` sudah merespons dengan daftar jabatan dan metadata pagination; Tera perlu mengambil semua halaman.
- `GET /api/simpeg/pegawai/{id_peg}/atasan?as_of=YYYY-MM-DD` sudah merespons dengan penempatan dan rantai atasan; Tera perlu mengambilnya pada tanggal mulai siklus dan menyimpan snapshot.
- Contoh `as_of=2026-07-01` berasal dari akun uji yang memang seharusnya mengikuti rantai Kantor Pusat meskipun lokasi penempatannya berkode KC. Ini memvalidasi bahwa pemilihan rantai tidak hanya berdasarkan kantor fisik; bug absensi yang disebutkan berada di sistem lain.
- Opsional: tambahkan `GET /api/simpeg/unit-kerja` jika katalog unit terpisah dibutuhkan. API gabungan juga boleh, selama dua kebutuhan wajib di atas tetap tersedia dan semantiknya sama.
- Lanjutkan uji terhadap mutasi antarperiode, pegawai Kankas, dan Kepala Cabang yang penilainya Kepala Wilayah. Contoh yang dibagikan belum membuktikan ketiga kasus tersebut.
- Contoh aturan tanggal: siklus 1 Juni–31 Agustus memakai penempatan DPK bila berlaku pada 1 Juni; siklus berikutnya memakai penempatan IT bila mutasinya sudah efektif pada tanggal mulai siklus baru.
