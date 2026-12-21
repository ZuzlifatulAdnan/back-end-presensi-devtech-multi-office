# Dokumentasi Backend Presensi DevTech (Multi-Kantor)

Referensi untuk migrasi backend dari **Laravel ke Rust**.

- **Tanggal dokumen:** 2026-12-20
- **Sumber:** kode di repo ini (`routes/`, `app/`, `config/`, `database/migrations/`). Route dicek langsung dengan `php artisan route:list`.
- **Tidak dijadikan acuan:** `API_DOCUMENTATION.md` dan `docs/*.md`. Sebagian sudah tidak sesuai kode. Contoh: `/api/check-qr` didokumentasikan, tetapi tidak ada di `routes/api.php`.
- **Stack saat ini:** PHP 8.3, Laravel 12, Sanctum 4 (token API), Filament 4 (panel admin di `/admin`), Fortify (auth web), MySQL, zona waktu `Asia/Jakarta`.
- **Konsumen:** aplikasi Flutter lewat `/api/*`, dan admin/HR lewat `/admin`.

**Cara membaca:**
- Bagian 3–5 adalah inti untuk menulis ulang di Rust.
- Bagian 8 adalah skema database.
- Bagian 9 berisi temuan yang perlu diputuskan sebelum migrasi dimulai.

---

## Daftar isi

1. [Cakupan](#1-cakupan)
2. [Kontrak yang harus dipertahankan](#2-kontrak-yang-harus-dipertahankan)
3. [Daftar endpoint API (43)](#3-daftar-endpoint-api-43)
4. [Perilaku per endpoint](#4-perilaku-per-endpoint)
5. [Logika domain](#5-logika-domain)
6. [Panel admin (Filament)](#6-panel-admin-filament)
7. [Command, job, dan integrasi](#7-command-job-dan-integrasi)
8. [Skema database](#8-skema-database)
9. [Temuan: keamanan, bug, dan inkonsistensi](#9-temuan-keamanan-bug-dan-inkonsistensi)
10. [Data dan berkas yang perlu dipindahkan](#10-data-dan-berkas-yang-perlu-dipindahkan)
11. [Urutan migrasi yang disarankan](#11-urutan-migrasi-yang-disarankan)
12. [Keputusan yang dibutuhkan sebelum mulai](#12-keputusan-yang-dibutuhkan-sebelum-mulai)
13. [Lampiran: file sumber](#13-lampiran-file-sumber)

---

## 1. Cakupan

| Bagian | Jumlah | Migrasi ke Rust? |
|---|---|---|
| REST API `/api/*` | 43 endpoint | **Ya, wajib** (dipakai Flutter) |
| Service domain | 4 service, 2 helper (`ApiResponse`, `WorkdayCalculator`) | **Ya, inti** |
| Auth web Fortify (`/login`, `/register`, `/forgot-password`, 2FA, ubah profil web) | 23 route | Perlu keputusan (lihat 9, S1) |
| Panel admin Filament `/admin` | 14 resource, 3 halaman, 5 widget | Tidak disarankan sekarang. Tetap di Laravel atau bangun ulang nanti |
| Console command | 2 (+1 contoh bawaan `inspire`) | Ya untuk `holidays:generate-weekends`. Yang lain tidak |
| Observer | 1 (`LeaveTypeObserver`) | Ya, logikanya (lihat 5.5) |
| Controller web lama (`app/Http/Controllers/*.php`, bukan `Api/`) | 3 | **Tidak**. Tidak terdaftar di route (kode mati) |

---

## 2. Kontrak yang harus dipertahankan

### 2.1 Autentikasi API

- Header: `Authorization: Bearer {token}`, `Accept: application/json`.
- **Format token Sanctum:** `{id}|{plain}`. Di database, kolom `personal_access_tokens.token` berisi `sha256(plain)` dalam hex. Rust cukup memisahkan bagian sebelum dan sesudah `|`, lalu mencocokkan `sha256(plain)`. Dengan begitu token lama tetap berlaku setelah cutover.
- Token **tidak kedaluwarsa** (`config/sanctum.php`: `expiration = null`).
- Password memakai **bcrypt** (`$2y$...`). Tidak ada `config/hashing.php`, jadi default Laravel berlaku. Hash lama bisa langsung dipakai.
- Login menormalkan email (`trim` + `lowercase`).
- Rate limit:
  - `POST /api/login`: route `throttle:20,1`, ditambah pembatasan di aplikasi: 5 kegagalan per kombinasi `email|IP` dalam 60 detik.
  - Check-in dan check-out: `throttle:30,1`.
  - Ubah password: `throttle:10,1`.

### 2.2 Bentuk respons

**Envelope standar** (`App\Support\ApiResponse`):

```json
{ "success": true, "message": "...", "data": {}, "meta": {} }
```

**Error:**

```json
{ "success": false, "message": "...", "errors": {}, "data": {} }
```

- Validasi gagal (422): `message` berisi pesan pertama, `errors` berisi peta field → daftar pesan.
- `meta` muncul untuk daftar: `total` (non-paginasi) atau `current_page`, `last_page`, `per_page`, `from`, `to`, `total` (paginasi).
- **Beberapa endpoint memakai bentuk lama** yang harus tetap dikirim karena aplikasi Flutter versi lama membacanya (lihat kolom "Respons" di bagian 3):
  - `attendance` dan `data` sekaligus pada check-in/out.
  - `company` dan `data` pada `/api/company`.
  - `status: "Success"` pada `/api/api-user/edit`.
  - Kunci datar pada login/me: `role`, `work_mode`, `company`, `position`, `default_shift`, `department`.
  - Lembur dan catatan (`/api/overtime*`, `/api/api-notes`) tidak memakai envelope sama sekali.

### 2.3 Pemetaan error global (`bootstrap/app.php`)

Berlaku hanya untuk path `api/*`:

| Exception | HTTP | Pesan / isi |
|---|---|---|
| `BusinessRuleException` (`AttendanceException`, `LeaveException`) | sesuai kode error (400–503) | pesan domain. Jika ada context, dikirim di `data` |
| `ValidationException` | 422 | pesan error pertama; `errors` berisi semua field |
| `AuthenticationException` | 401 | "Sesi Anda telah berakhir. Silakan masuk kembali." |
| `ModelNotFoundException`, `NotFoundHttpException` | 404 | "Data yang diminta tidak ditemukan." |
| `TooManyRequestsHttpException` | 429 | "Terlalu banyak permintaan. Silakan coba lagi sebentar lagi." |
| `HttpExceptionInterface` lain | kode asli | pesan Symfony |
| Lainnya | 500 | "Terjadi kesalahan pada server. Silakan coba lagi." (jika `APP_DEBUG=false`) |

Catatan: `OvertimeController` menangkap semua exception sendiri dan mengembalikan 500 dengan detail `error: $th->getMessage()`. Lihat temuan S4.

### 2.4 Waktu dan format

- Zona waktu aplikasi: `Asia/Jakarta` (`config/app.php`). Semua "hari ini", jam check-in, dan perhitungan memakai zona ini. Status lembur memakai `Asia/Jakarta` secara eksplisit.
- Tanggal: `Y-m-d`. Jam di respons: `H:i` (kolom DB `TIME` bisa `H:i:s`).
- Timestamp di respons: ISO 8601 dengan offset (`toIso8601String()`).
- **Kolom `created_at`/`updated_at` di database disimpan dalam waktu lokal Jakarta, bukan UTC.** Rust harus menulis nilai yang sama agar data tidak bergeser.
- Hari kerja: Senin–Jumat. Akhir pekan: Sabtu dan Minggu.

### 2.5 Penyimpanan file

- Disk `public`: root `storage/app/public`, URL `{APP_URL}/storage/{path}`. Visibilitas `public` (`config/filesystems.php`).

| Jenis file | Pola path | Batas | Tipe |
|---|---|---|---|
| Foto check-in | `attendances/{YYYY}/{MM}/{userId}-in-{YmdHis}.{ext}` | 4 MB | jpeg, jpg, png, webp |
| Foto check-out | `attendances/{YYYY}/{MM}/{userId}-out-{YmdHis}.{ext}` | 4 MB | jpeg, jpg, png, webp |
| Lampiran cuti | `leave-attachments/{YYYY}/{MM}/{userId}-{YmdHis}.{ext}` | 5 MB | jpeg, jpg, png, webp, pdf |
| Dokumen lembur | `overtime_documents/{nama acak}` | 2 MB | pdf, jpg, jpeg, png |
| Foto profil | `images/users/{userId}-{YmdHis}.{ext}` | 2 MB | jpeg, jpg, png, webp |
| Logo kantor, aset aplikasi | `logo_path`, `logo_dark_path`, `favicon_path`, `login_banner_path` | — | diunggah dari Filament |

### 2.6 Cache

| Key | TTL | Isi | Invalidasi |
|---|---|---|---|
| `geofence.active_companies` | 600 detik | kantor aktif yang punya koordinat | otomatis saat `Company` disimpan atau dihapus |
| `app_settings.singleton` | 3600 detik | baris `app_settings` | otomatis saat `AppSetting` disimpan atau dihapus |

Store default: `database` (`CACHE_STORE`). Rust boleh membaca langsung dari DB, tetapi efeknya harus sama: perubahan pengaturan langsung berlaku.

---

## 3. Daftar endpoint API (43)

Keterangan kolom **Respons**:
- **E**: envelope `{success, message, data, meta?}`.
- **C**: campuran (envelope + kunci lama).
- **L**: format lama tanpa envelope.

| # | Method | Path | Auth | Handler (`Api\...`) | Respons | Catatan |
|---|---|---|---|---|---|---|
| 1 | GET | `/api/app-settings` | publik | `AppSettingController@show` | E | branding + flag |
| 2 | POST | `/api/login` | publik, throttle 20/mnt | `AuthController@login` | C | token + profil |
| 3 | POST | `/api/logout` | Bearer | `AuthController@logout` | E | hapus token saat ini |
| 4 | POST | `/api/logout-all` | Bearer | `AuthController@logoutAll` | E | hapus semua token |
| 5 | GET | `/api/me` | Bearer | `AuthController@me` | C | profil |
| 6 | GET | `/api/user` | Bearer | `AuthController@me` | C | alias `/me` |
| 7 | POST | `/api/update-profile` | Bearer | `AuthController@updateProfile` | E | simpan `face_embedding` |
| 8 | POST | `/api/update-fcm-token` | Bearer | `AuthController@updateFcmToken` | E | |
| 9 | GET | `/api/api-user/{id}` | Bearer | `UserController@getUserId` | E | diri sendiri, atau role admin/manager/hr |
| 10 | POST | `/api/api-user/edit` | Bearer | `UserController@updateProfile` | C | ada `status: "Success"` |
| 11 | POST | `/api/api-user/update-password` | Bearer, throttle 10/mnt | `UserController@updatePassword` | E | |
| 12 | POST | `/api/change-password` | Bearer, throttle 10/mnt | `UserController@updatePassword` | E | alias #11 |
| 13 | GET | `/api/company` | Bearer | `CompanyController@show` | C | kantor user |
| 14 | GET | `/api/companies` | Bearer | `CompanyController@index` | E | kantor yang boleh dipakai |
| 15 | GET | `/api/attendance/pre-check` | Bearer | `AttendanceController@preCheck` | E | peta + blocker |
| 16 | GET | `/api/attendance/locations` | Bearer | `AttendanceController@locations` | E | daftar kantor |
| 17 | GET | `/api/attendance/today` | Bearer | `AttendanceController@today` | E | status hari ini |
| 18 | GET | `/api/attendance/summary` | Bearer | `AttendanceController@summary` | E | rekap bulanan |
| 19 | GET | `/api/attendance/history` | Bearer | `AttendanceController@index` | E | filter + paginasi |
| 20 | POST | `/api/attendance/check-in` | Bearer, throttle 30/mnt | `AttendanceController@checkin` | C | 201 |
| 21 | POST | `/api/attendance/check-out` | Bearer, throttle 30/mnt | `AttendanceController@checkout` | C | |
| 22 | POST | `/api/checkin` | Bearer, throttle 30/mnt | `AttendanceController@checkin` | C | alias #20 (legacy) |
| 23 | POST | `/api/checkout` | Bearer, throttle 30/mnt | `AttendanceController@checkout` | C | alias #21 (legacy) |
| 24 | GET | `/api/is-checkin` | Bearer | `AttendanceController@isCheckedin` | C | legacy, hanya hari ini |
| 25 | GET | `/api/api-attendances` | Bearer | `AttendanceController@index` | E | alias #19 (legacy) |
| 26 | POST | `/api/start-overtime` | Bearer | `OvertimeController@startOvertime` | L | 201, tanpa `data` |
| 27 | POST | `/api/end-overtime` | Bearer | `OvertimeController@endOvertime` | L | body `id` |
| 28 | GET | `/api/overtime-status` | Bearer | `OvertimeController@checkTodayOvertimeStatus` | L | status lembur hari ini |
| 29 | GET | `/api/overtimes` | Bearer | `OvertimeController@index` | L | `?month=YYYY-MM` |
| 30 | GET | `/api/leave-types` | Bearer | `LeaveController@getLeaveTypes` | E | |
| 31 | GET | `/api/leave-balance` | Bearer | `LeaveController@getBalance` | E | `?year=` |
| 32 | GET | `/api/leaves` | Bearer | `LeaveController@index` | E | filter + paginasi |
| 33 | POST | `/api/leaves` | Bearer | `LeaveController@store` | E | 201, multipart |
| 34 | GET | `/api/leaves/{id}` | Bearer | `LeaveController@show` | E | pemilik atau approver |
| 35 | PUT, POST | `/api/leaves/{id}` | Bearer | `LeaveController@update` | E | hanya pemilik, status pending |
| 36 | POST | `/api/leaves/{id}/cancel` | Bearer | `LeaveController@cancel` | E | hanya pemilik, status pending |
| 37 | POST | `/api/leaves/{id}/approve` | Bearer + role | `LeaveController@approve` | E | role admin/manager/hr |
| 38 | POST | `/api/leaves/{id}/reject` | Bearer + role | `LeaveController@reject` | E | role admin/manager/hr, `notes` wajib |
| 39 | GET | `/api/api-notes` | Bearer | `NoteController@index` | L | `{notes: [...]}` |
| 40 | POST | `/api/api-notes` | Bearer | `NoteController@store` | L | 201, `{message}` saja |
| 41 | GET | `/api/api-notes/{api_note}` | Bearer | `NoteController@show` | — | **method tidak ada → 500** (B2) |
| 42 | PUT, PATCH | `/api/api-notes/{api_note}` | Bearer | `NoteController@update` | — | **method tidak ada → 500** (B2) |
| 43 | DELETE | `/api/api-notes/{api_note}` | Bearer | `NoteController@destroy` | — | **method tidak ada → 500** (B2) |

---

## 4. Perilaku per endpoint

### 4.1 Login dan sesi

**`POST /api/login`** (publik)
- Validasi: `email` (wajib, format RFC, maks 255), `password` (wajib), `fcm_token` (opsional, maks 512), `device_name` (opsional, maks 100).
- Alur:
  1. Cek rate limit `email|IP`. Jika terlampaui, kembalikan error rate limit (lihat B3).
  2. Cari user berdasarkan email.
  3. Cocokkan password (bcrypt). Jika gagal: catat kegagalan rate limit, lalu kembalikan 401 "Email atau password salah.".
  4. Jika berhasil: reset rate limit. Simpan `fcm_token` jika dikirim. Buat token Sanctum dengan nama `device_name` atau `auth_token`.
- Respons 200: `{success: true, message: "Login berhasil.", token, data: {user, app}, user, role, work_mode, company, position, default_shift, default_shift_detail, department}`. Bentuk profil dijelaskan di bawah.

**Bentuk profil** (dipakai login, `/me`, `/user`):
- `user` (UserResource): `id`, `name`, `email`, `phone`, `role`, `position`, `department`, `jabatan_id`, `departemen_id`, `shift_kerja_id`, `company_id`, `work_mode`, `image_url` (URL absolut), `face_embedding`, `fcm_token`, `jabatan`, `departemen`, `shift_kerja`, `company` (jika relasi di-load), `created_at`, `updated_at` (timestamp mentah).
- `data.app`: AppSettingResource (lihat 4.3).
- `company`: CompanyResource, atau `null`.
- `position`: `{id, name}` atau `null`. `department`: `{id, name}` atau `null`.
- `default_shift`: `{id, name}`. `default_shift_detail`: `{id, name, start_time, end_time}` (mentah `HH:MM:SS`).

**`GET /api/me`** dan **`GET /api/user`**: bentuk profil yang sama, tanpa token. Pesan "Data profil berhasil dimuat.".

**`POST /api/logout`**: hapus token yang dipakai. Pesan "Berhasil keluar.".

**`POST /api/logout-all`**: hapus semua token user. Pesan "Berhasil keluar dari semua perangkat.".

**`POST /api/update-profile`** (route name `api.face.update`)
- Body: `face_embedding` (wajib, string).
- Simpan ke `users.face_embedding`. Respons: UserResource + relasi, pesan "Data wajah berhasil diperbarui.".

**`POST /api/update-fcm-token`**
- Body: `fcm_token` (wajib, maks 512). Pesan "FCM token berhasil diperbarui.".

**`GET /api/api-user/{id}`**
- Diizinkan untuk diri sendiri, atau role `admin`, `manager`, `hr`. Selain itu 403 "Anda tidak berhak mengakses data pengguna ini.".
- 404 "Pengguna tidak ditemukan.".
- Respons: `{user: UserResource}`.

**`POST /api/api-user/edit`** (`UserController@updateProfile`)
- Target selalu pengguna yang login (bukan id dari body).
- Field opsional: `name` (maks 255), `email` (RFC, maks 255, unik kecuali diri sendiri), `phone` (nullable, maks 32), `image` (jpeg, jpg, png, webp, maks 2 MB).
- Jika ada foto baru: simpan ke `images/users/...`, hapus foto lama.
- Respons: `{success, message: "Profil berhasil diperbarui.", data: UserResource, status: "Success"}`.

**`POST /api/api-user/update-password`** dan **`POST /api/change-password`** (sama)
- Validasi:
  - `current_password`: wajib, harus cocok dengan hash saat ini. Jika tidak: "Password lama tidak sesuai.".
  - `password`: wajib, minimal 8 karakter, mengandung huruf dan angka, harus cocok dengan `password_confirmation`, dan harus berbeda dari `current_password`.
- Alur: simpan hash baru, set `password_changed_at = now()`, cabut semua token lain. Token yang sedang dipakai tetap aktif.
- Respons: `{password_changed_at}`, pesan "Password berhasil diubah. Perangkat lain telah dikeluarkan.".

### 4.2 Aplikasi dan kantor

**`GET /api/app-settings`** (publik)
- Mengembalikan AppSettingResource. Jika baris `app_settings` belum ada, otomatis dibuat dengan `app_name` dari config dan `primary_color = #2563eb`.
- Isi respons:
  - `app_name`, `app_short_name` (default ke `app_name`), `tagline`.
  - `logo_url`, `logo_dark_url` (fallback ke logo terang), `favicon_url`, `login_banner_url`.
  - `theme`: `primary_color`, `secondary_color`.
  - `company`: `name`, `address`, `support_email`, `support_phone`, `website`.
  - `version`: `android_latest`, `android_minimum`, `ios_latest`, `ios_minimum`, `force_update`.
  - `maintenance`: `enabled`, `message`.
  - `attendance`: `photo_required`, `wfh_enabled`, `wfh_photo_required`, `wfh_notes_required`, `block_mock_location`, `accuracy_tolerance_meters`.
  - `map`: `default_zoom`, `tile_url` (default OpenStreetMap), `attribution`.
  - `updated_at`.

**`GET /api/company`**
- Jika `users.company_id` terisi: kembalikan kantor itu, walaupun nonaktif.
- Jika kosong: kembalikan kantor aktif pertama (urut nama).
- 404 "Lokasi kantor belum dikonfigurasi.".
- Respons: `{success, message: "Data kantor berhasil dimuat.", data: CompanyResource, company: CompanyResource}`.

**`GET /api/companies`**
- Daftar kantor yang boleh dipakai user (lihat 5.1). Respons E dengan `meta.total`.

**CompanyResource:** `id`, `name`, `email`, `address`, `latitude`, `longitude` (float), `radius_km`, `radius_meters`, `attendance_type`, `is_active`, `logo_url`.

### 4.3 Presensi

**Aturan umum:** mode kerja dan batas radius dijelaskan di 5.1 dan 5.2. Shift, terlambat, dan pulang cepat dijelaskan di 5.3.

**`GET /api/attendance/pre-check?latitude&longitude`**
- Query opsional: `latitude` (−90…90), `longitude` (−180…180).
- Respons (data):
  - `server_time`, `date` (Y-m-d), `is_weekend`, `is_holiday`.
  - `next_action`: `check_in` | `check_out` | `done`.
  - `can_check_in` = belum ada absensi hari ini **dan** `blockers` kosong.
  - `can_check_out` = ada absensi yang belum pulang **dan** maintenance tidak aktif. Perhatikan: tidak memeriksa lokasi atau cuti.
  - `blockers`: daftar pesan (unik). Kemungkinan pesan:
    - maintenance: pesan dari setting, atau "Aplikasi sedang dalam pemeliharaan.".
    - cuti disetujui hari ini: "Anda sedang dalam masa {jenis cuti} yang telah disetujui.".
    - sudah pulang: "Presensi hari ini sudah lengkap.".
    - WFO tanpa koordinat: "Lokasi GPS belum terdeteksi.".
    - WFO di luar radius: "Anda berada di luar radius kantor.".
  - `work_mode`: `default`, `allowed`, `requires_location` (true jika default WFO), `location_ready`.
  - `requirements`: `photo_required`, `remote_photo_required`, `remote_notes_required`, `block_mock_location`, `accuracy_tolerance_meters`.
  - `map`: `default_zoom`, `tile_url`, `attribution`, `user_position`.
  - `nearest_location`: kantor terdekat beserta `distance_meters` dan `within_radius`, atau `null`.
  - `locations`: daftar kantor dengan jarak, diurutkan jarak naik.
  - `shift`: `id`, `name`, `start_time`, `end_time` (HH:MM), `grace_period_minutes`, `is_cross_day`, `starts_at`, `ends_at` (ISO 8601).
  - `attendance`: AttendanceResource hari ini, atau `null`.

**`GET /api/attendance/locations?latitude&longitude`**
- Sama dengan pre-check, tetapi respons hanya berisi `locations`, `nearest_location`, dan `map`.

**`GET /api/attendance/today`**
- Respons: `checkedin`, `checkedout`, `next_action`, `attendance`.
- Hanya melihat absensi **hari ini** (lihat B6).

**`GET /api/is-checkin`** (legacy)
- Respons: `{success, checkedin, checkedout, data}`. Hanya hari ini.

**`GET /api/attendance/summary?year&month`**
- Default: bulan dan tahun sekarang. Rumus di 5.6.
- Respons: `year`, `month`, `period: {start, end}`, `total_present`, `on_time`, `late`, `late_minutes`, `work_minutes`, `by_work_mode: {wfo, wfh, wfa}`, `approved_leave_days`.

**`GET /api/attendance/history`** dan **`GET /api/api-attendances`** (alias)
- Filter: `date` (Y-m-d), `from`, `to` (`to` ≥ `from`), `month` (1–12), `year` (2000–2100), `status` (`on_time`|`late`|`absent`), `work_mode` (`wfo`|`wfh`|`wfa`).
- Paginasi: jika ada `page` atau `per_page`. Default 25 per halaman, maksimal 200. Jika tidak ada, kembalikan maksimal 500 record dengan `meta.total`.
- Urutan: `date` desc, lalu `time_in` desc.

**`POST /api/attendance/check-in`** (alias `/api/checkin`)
- Input:
  - `latitude`, `longitude`: wajib.
  - `work_mode`: opsional, `wfo`|`wfh`|`wfa` (huruf kecil otomatis).
  - `notes` (maks 1000), `address` (maks 500).
  - `photo`: opsional, jpeg/jpg/png/webp, maks 4 MB.
  - `is_mock_location`: boolean (dari multipart, string diubah ke boolean).
  - `accuracy`: numerik ≥ 0. **Divalidasi, tetapi tidak dipakai** (lihat B17).
  - `device_info`: maks 255.
- Urutan pemeriksaan (berhenti di error pertama):
  1. Maintenance aktif → **503**, pesan dari setting atau "Aplikasi sedang dalam pemeliharaan. Silakan coba beberapa saat lagi.".
  2. Mode kerja (dari request, atau `users.work_mode`) harus ada di daftar `allowed` (5.2). Jika tidak: **403** "Mode kerja {MODE} tidak diizinkan untuk akun Anda.", dengan `data.allowed_work_modes`.
  3. `block_mock_location` aktif dan `is_mock_location = true` → **422** "Lokasi palsu (fake GPS) terdeteksi. Matikan aplikasi lokasi palsu lalu coba lagi.".
  4. Sudah ada absensi hari ini (apa pun statusnya) → **409** "Anda sudah melakukan absen masuk hari ini.".
  5. Cuti disetujui yang mencakup hari ini → **409** "Anda sedang dalam masa {jenis} yang telah disetujui pada tanggal ini.".
  6. Geofence (hanya untuk WFO):
     - Tidak ada kantor aktif yang bisa dipakai user → **422** "Belum ada lokasi kantor aktif yang dikonfigurasi. Hubungi admin.".
     - Tidak ada kantor dalam radius → **422** "Anda berada di luar radius kantor." dengan `data.distance_meters`, `data.nearest_location`, `data.radius_meters`.
     - Ada kantor dalam radius → `company_id` = kantor terdekat yang masih dalam radius.
     - Untuk WFH/WFA: tidak ada pengecekan radius. `company_id` = `users.company_id` (boleh null).
  7. Bukti:
     - Foto wajib jika `attendance_photo_required` **atau** (remote dan `wfh_photo_required`). Pesan: **422** "Foto bukti absen masuk wajib dilampirkan.".
     - Remote dan `wfh_notes_required` dan `notes` kosong → **422** "Catatan aktivitas wajib diisi untuk presensi WFH/WFA.".
  8. Hitung shift hari ini (5.3). `late_minutes` > 0 → `status = late`, selain itu `on_time`.
  9. Simpan foto (jika ada).
  10. Insert:
      - `user_id`, `shift_id`, `company_id`, `date` (hari ini), `time_in` (sekarang), `latlon_in` (`"lat,lng"` apa adanya), `photo_in`, `notes_in`, `address_in`.
      - `distance_in_meters` (dibulatkan integer), `is_mock_location`, `device_info`.
      - `status`, `work_mode`, `is_weekend`, `is_holiday`, `holiday_work` (= punya shift dan (akhir pekan atau libur)), `late_minutes`.
      - Jika insert gagal karena unique `(user_id, date)` → **409** "Anda sudah melakukan absen masuk hari ini." dan foto yang sudah diunggah dihapus.
- Respons **201**: `{success: true, message: "Absen masuk berhasil.", data: AttendanceResource, attendance: AttendanceResource}`.

**`POST /api/attendance/check-out`** (alias `/api/checkout`)
- Input: `latitude`, `longitude` (wajib), `notes`, `address`, `photo` (sama dengan check-in), `is_mock_location`, `device_info`. Tidak ada `work_mode`.
- Urutan:
  1. Maintenance → **503** (sama dengan check-in).
  2. Cari absensi terbuka (5.3, aturan lintas hari). Jika tidak ketemu:
     - Sudah pulang hari ini → **409** "Anda sudah melakukan absen pulang hari ini.".
     - Lainnya → **409** "Anda belum melakukan absen masuk.".
  3. `block_mock_location` dan mock → **422** (sama dengan check-in).
  4. Geofence: jika bukan remote, tidak dalam radius, **dan** ada kantor yang tersedia → **422** "Anda berada di luar radius kantor untuk absen pulang." dengan `distance_meters`, `nearest_location`. Jika tidak ada kantor tersedia, pemeriksaan ini dilewati (lihat B5).
  5. Bukti: foto wajib hanya jika `attendance_photo_required`. Ini **tidak** memakai `wfh_photo_required` (lihat B4). Pesan: **422** "Foto bukti absen pulang wajib dilampirkan.".
  6. Simpan foto dengan suffix `out`.
  7. Update record:
     - `time_out` (sekarang), `latlon_out`, `address_out`, `notes_out` (tetap jika kosong), `photo_out` (tetap jika tidak ada upload baru).
     - `distance_out_meters` (dibulatkan integer).
     - `early_leave_minutes` dan `work_duration_minutes` (5.3).
     - `company_id` **tidak** diubah.
- Respons **200**: `{success: true, message: "Absen pulang berhasil.", data, attendance}`.

**AttendanceResource:** `id`, `user_id`, `date`, `time_in`, `time_out` (H:i), `status`, `status_label` (Tepat Waktu / Terlambat / Alpa), `work_mode`, `work_mode_label` (huruf besar), `is_remote`, `is_checked_out`, `late_minutes`, `early_leave_minutes`, `work_duration_minutes`, `is_weekend`, `is_holiday`, `holiday_work`, `is_mock_location`, `shift_id`, `company_id`, `latlon_in`, `latlon_out`, `check_in` dan `check_out` (masing-masing: `latlon`, `coordinates {latitude, longitude}`, `address`, `photo_url`, `notes`, `distance_meters`), `shift` (jika di-load: `id`, `name`, `start_time`, `end_time`, `is_cross_day`), `company` (jika di-load: `id`, `name`, `address`), `created_at`, `updated_at`.

### 4.4 Lembur

Semua endpoint lembur memakai format lama (tanpa envelope). Field lembur: `id`, `user_id`, `date`, `start_time` (H:i), `end_time` (H:i atau null), `reason`, `document` (**path relatif, bukan URL**), `status`, `notes`, `approved_at`, `approved_by`, `created_at`, `updated_at`.

**`POST /api/start-overtime`**
- Input: `notes` (maks 255), `reason` (maks 255), `start_document_path` (pdf/jpg/jpeg/png, maks 2 MB).
- Validasi gagal → **422** `{message: "Semua kolom harus diisi.", errors}`.
- Jika sudah ada lembur hari ini yang dimulai dan belum diakhiri → **422** "Anda sudah memulai lembur hari ini.".
- Simpan: `date` = hari ini, `start_time` = H:i sekarang, `status = pending`, `reason`, `notes`, `document`.
- Respons **201**: `{message: "Lembur berhasil dimulai"}`. **Tidak mengembalikan id.** Klien mendapat id dari `GET /api/overtime-status`.

**`POST /api/end-overtime`**
- Input: `id` (wajib, harus ada di `overtimes`), `reason` (opsional).
- Cari dengan `id` dan `user_id` pemilik. Tidak ketemu → **404** "Data lembur tidak ditemukan.".
- Sudah ada `end_time` → **400** "Data lembur sudah diakhiri.".
- Update: `end_time` = H:i sekarang, `reason` (jika dikirim), **`status = pending`** (status di-reset).
- Respons **200**: `{data: <Overtime>, message: "Lembur berhasil diselesaikan dan menunggu persetujuan"}`.

**`GET /api/overtime-status`**
- Ambil lembur terbaru hari ini (zona `Asia/Jakarta`):
  - Tidak ada → `status: not_started`, "Belum ada lembur hari ini", `data: null`.
  - Ada, `start_time` terisi, `end_time` kosong → `in_progress`, "Lembur sedang berlangsung".
  - Ada, keduanya terisi → `completed`, "Lembur telah selesai, menunggu persetujuan" (pesan ini tetap muncul walaupun sudah disetujui; lihat B12).

**`GET /api/overtimes?month=YYYY-MM`**
- Semua lembur user, urut `date` desc. Tanpa paginasi dan tanpa batas.
- Filter `month` diparse dengan `explode('-')`. Format salah → **422** "Format bulan tidak valid. Gunakan YYYY-MM.".

Persetujuan lembur hanya ada di Filament (lihat 6). Tidak ada endpoint approve untuk lembur.

### 4.5 Izin dan cuti

**`GET /api/leave-types`**: daftar `{id, name, quota_days, is_paid}`, urut nama.

**`GET /api/leave-balance?year=`**: saldo user untuk tahun tersebut (default tahun sekarang). Setiap item: `id`, `employee_id`, `leave_type_id`, `year`, `quota_days`, `used_days`, `remaining_days`, `carry_over_days`, `last_updated`, `created_at`, `updated_at`, `leave_type: {id, name, is_paid}`. Endpoint ini **tidak** membuat saldo yang belum ada.

**`GET /api/leaves`**
- Filter: `status` (`pending`|`approved`|`rejected`|`cancelled`), `year` (berdasarkan `start_date`).
- Paginasi jika ada `page` atau `per_page` (default 25, maks 100). Jika tidak, maksimal 300 record dengan `meta.total`.
- Urut `created_at` desc.

**`GET /api/leaves/{id}`**
- 404 "Pengajuan tidak ditemukan.".
- 403 "Anda tidak berhak mengakses pengajuan ini." jika bukan pemilik dan bukan approver (`admin`, `manager`, `hr`).

**`POST /api/leaves`** (multipart jika ada lampiran)
- Validasi:
  - `leave_type_id`: wajib, harus ada.
  - `start_date`, `end_date`: wajib, format `Y-m-d`, `end_date` ≥ `start_date`.
  - `reason`: wajib, 5–1000 karakter.
  - `attachment`: opsional, jpeg/jpg/png/webp/pdf, maks 5 MB.
- Alur (`LeaveService::create`):
  1. Cek overlap dengan pengajuan **pending atau approved** milik user → **409** "Anda sudah memiliki pengajuan pada rentang tanggal tersebut.".
  2. Hitung hari kerja (5.4). Jika < 1 → **422** "Rentang tanggal yang dipilih tidak mengandung hari kerja.".
  3. Ambil atau buat saldo `(user, jenis, tahun start_date)`. Jika belum ada, dibuat dengan `quota_days` dari jenis.
  4. `remaining_days < total` → **422** "Sisa kuota {jenis} tidak mencukupi." dengan `data.remaining_days`, `data.requested_days`.
  5. Simpan lampiran (jika ada).
  6. Simpan pengajuan dengan `status = pending`. **Saldo belum dipotong.**
- Respons **201**: "Pengajuan berhasil dikirim.".

**`PUT` atau `POST /api/leaves/{id}`**
- Hanya pemilik. Lain: **403** "Anda hanya dapat mengubah pengajuan milik sendiri.".
- Harus `pending`. Lain: **409** "Pengajuan yang sudah diproses tidak dapat diubah.".
- Field bersifat opsional (`sometimes`). Cek overlap (kecuali dirinya sendiri), hari kerja, dan saldo, sama seperti create.
- Lampiran baru: ganti. Lampiran lama dihapus dari storage setelah simpan. `remove_attachment = true`: hapus lampiran.
- Respons: "Pengajuan berhasil diperbarui.".

**`POST /api/leaves/{id}/cancel`**
- Hanya pemilik (403 "Anda hanya dapat membatalkan pengajuan milik sendiri.").
- Harus `pending` (409 "Pengajuan yang sudah diproses tidak dapat dibatalkan.").
- Set `status = cancelled`, `cancelled_at = now()`. Saldo tidak berubah.

**`POST /api/leaves/{id}/approve`**
- Role `admin`, `manager`, `hr`. Lain: **403** "Anda tidak berhak menyetujui pengajuan." (lihat B22).
- Dalam transaksi, dengan `lockForUpdate()` pada baris saldo:
  1. Harus `pending`. Lain: **409** "Pengajuan sudah diproses sebelumnya.".
  2. Hitung ulang hari kerja memakai data libur terbaru.
  3. Saldo `(employee, leave_type, tahun start_date)` tidak ada → **422** "Kuota cuti untuk jenis dan tahun ini belum tersedia.".
  4. `remaining_days < total` → **422** "Sisa kuota tidak mencukupi. Dibutuhkan X hari, tersedia Y hari.".
  5. `used_days += total`, `remaining_days -= total`, `last_updated = now()`.
  6. Pengajuan: `status = approved`, `approved_by`, `approved_at`, `total_days` diperbarui.

**`POST /api/leaves/{id}/reject`**
- Role `admin`, `manager`, `hr`. Body `notes` wajib (maks 1000): "Alasan penolakan wajib diisi.".
- Harus `pending` (409 "Pengajuan sudah diproses sebelumnya.").
- Set `status = rejected`, `approved_by`, `approved_at` (kolom ini juga dipakai sebagai waktu keputusan penolakan), `notes`. Saldo tidak berubah.

**LeaveResource:** `id`, `employee_id`, `leave_type_id`, `start_date`, `end_date`, `total_days`, `reason`, `status`, `status_label` (Menunggu / Disetujui / Ditolak / Dibatalkan), `can_edit` dan `can_cancel` (keduanya = status pending), `attachment` (`{url, name, mime, size}` atau `null`), `notes`, `approved_at`, `cancelled_at`, `leave_type` (`{id, name, is_paid}`), `employee` (`{id, name}`), `approver` (`{id, name}`), `created_at`, `updated_at`.

### 4.6 Catatan pribadi

**`GET /api/api-notes`**: `{notes: [...]}`, milik user, urut id desc. Format lama tanpa envelope.

**`POST /api/api-notes`**
- Body: `title` dan `note`, keduanya wajib. Pesan validasi memakai default bahasa Inggris Laravel (tidak diterjemahkan).
- Respons **201**: `{message: "Note created successfully"}`. Tidak mengembalikan id.

**`GET`, `PUT`/`PATCH`, `DELETE /api/api-notes/{api_note}`**
- Route terdaftar, tetapi method `show`, `update`, `destroy` **tidak ada** di `NoteController`. Hasilnya error 500 (B2).
- Di Rust, implementasikan ketiganya dengan cek kepemilikan (`user_id` harus sama dengan user yang login). Controller Laravel saat ini tidak memiliki cek ini karena method-nya belum ada.

---

## 5. Logika domain

### 5.1 Multi-kantor dan geofence

**Model kantor (`companies`):** `name`, `address`, `latitude`, `longitude` (DECIMAL 10,7), `radius_km` (DECIMAL 6,2), `is_active`, `logo_path`, `attendance_type` (tidak dipakai server, lihat B17).

**Kantor yang dianggap valid:** `is_active = true` **dan** `latitude` serta `longitude` numerik. Pengecekan membaca nilai mentah, bukan hasil cast. Alasannya: string kosong berubah menjadi `0.0` lewat cast float, dan `0,0` lolos geofence.

**Kantor yang boleh dipakai user (`companiesFor`):**
- User dengan `company_id` terisi: hanya kantor itu, dan hanya jika valid (aktif dan punya koordinat). Jika tidak valid, daftar kosong.
- User dengan `company_id` null: **semua** kantor valid (mode multi-site).

**Jarak (Haversine):**

```
a = sin²(Δlat/2) + cos(lat1) · cos(lat2) · sin²(Δlon/2)
d = 2 · R · asin(min(1, sqrt(a)))     R = 6.371.000 m
```

**Radius:**
- `radius_m = radius_km × 1000`.
- Jika `radius_km ≤ 0` → 100 m (fallback agar data rusak tidak menjadi area tak terbatas).
- Dalam radius jika `d ≤ radius_m` (batas inklusif).

**Hasil evaluasi:**
- `nearest`: kantor dengan `d` terkecil, dari semua kantor yang tersedia (dalam atau luar radius).
- `matched`: kantor dengan `d` terkecil yang berada dalam radius. `null` jika tidak ada.
- `locations`: semua kantor, `distance_meters` dibulatkan 2 desimal, diurutkan `distance_meters` naik.

**Presensi WFO:** `company_id` = `matched`. Jika `matched` kosong → ditolak.

### 5.2 Mode kerja (WFO, WFH, WFA)

| `users.work_mode` | Mode yang diizinkan |
|---|---|
| `wfa` | wfo, wfh, wfa |
| `wfh` | wfo, wfh |
| lainnya (default `wfo`) | wfo |

- Jika `app_settings.wfh_enabled = false`: semua user hanya boleh `wfo`.
- Mode default di pre-check: `users.work_mode` jika termasuk daftar; selain itu `wfo`.
- WFH dan WFA disebut **remote**: tidak ada cek radius, dan foto/catatan mengikuti setting `wfh_*`.
- `requires_location` di pre-check = true hanya untuk WFO.
- Check-in boleh memakai mode yang diminta selama termasuk daftar diizinkan. Check-out tidak menerima mode (memakai mode dari check-in).

### 5.3 Shift, terlambat, pulang cepat, dan durasi

**Shift yang berlaku pada tanggal D:**
1. `shift_assignments` dengan `user_id`, `date = D`, dan `status = 'scheduled'`, jika ada → `shift_id`-nya.
2. Jika tidak ada → `users.shift_kerja_id`.
3. Jika tetap kosong → tidak ada shift (`shift = null`).
- Shift **tidak** dicek `is_active` (B20).

**Waktu shift:**
- `S` = `start_time` pada tanggal D.
- `E` = `end_time` pada tanggal D. Jika `E ≤ S`, `E` digeser +1 hari (shift lintas tengah malam).

**Terlambat (saat check-in `T`):**
- `S'` = `S`. Jika `is_cross_day` dan `T < S`, maka `S' = S − 1 hari`.
- `threshold = S' + grace_period_minutes`.
- `late_minutes = max(0, T − threshold)` dalam menit penuh (dipotong, bukan dibulatkan).
- `status = late` jika `late_minutes > 0`, selain itu `on_time`.
- Default `grace_period_minutes` = 10 (untuk shift baru; bisa diubah per shift).

**Pulang cepat (saat check-out `T_out`, tanggal absensi A):**
- `E` = end time pada A (aturan lintas hari di atas).
- `early_leave_minutes = max(0, E − T_out)` dalam menit penuh. Jika shift null → 0.
- Shift yang dipakai adalah shift yang **tersimpan di absensi** (`attendances.shift_id`), bukan resolve ulang.

**Durasi kerja:**
- `work_duration_minutes` = menit dari `time_in` ke `time_out` pada tanggal A. Jika `time_out < time_in`, `time_out` digeser +1 hari.
- Jika `time_in` atau `time_out` kosong → `null`.

**Absensi terbuka (untuk check-out):**
1. Absensi hari ini yang belum pulang.
2. Jika tidak ada, absensi **kemarin** yang belum pulang, **hanya jika** shift-nya `is_cross_day`.
3. Selain itu tidak ada.

### 5.4 Hari kerja dan libur

- Akhir pekan = Sabtu dan Minggu.
- `is_holiday` = ada baris di `holidays` dengan tanggal itu, **apa pun tipenya** (`national`, `company`, `weekend`). Kolom `is_official` **tidak** dipakai dalam perhitungan (B18).
- `holiday_work` = `shift != null` dan (`is_weekend` atau `is_holiday`).
- Hari kerja untuk cuti (`countWorkdaysExcludingHolidays`): tanggal dalam rentang yang bukan akhir pekan dan tidak ada di `holidays`.
- **Generate akhir pekan** (`WorkdayCalculator::generateWeekendForYear`): untuk setiap Sabtu dan Minggu di tahun tersebut, insert baris `holidays` dengan `name = 'Weekend'`, `type = weekend`, `is_official = false`. Tanggal yang sudah ada dilewati. Respons: `{inserted, skipped}`.
  - Dipanggil dari command `holidays:generate-weekends {year?}` (default tahun ini, valid 2020–2100) dan dari tombol di Filament.

### 5.5 Cuti: saldo dan aturan

- Saldo unik per `(employee_id, leave_type_id, year)`. Kolom: `quota_days`, `used_days`, `remaining_days`, `carry_over_days` (selalu 0; tidak pernah dihitung kode), `last_updated`.
- Tahun saldo = tahun dari `start_date`.
- Hari dihitung = hari kerja (5.4).
- **Potong saldo hanya saat approve.** Pengajuan pending tidak memotong saldo, sehingga beberapa pengajuan pending bisa melebihi sisa. Approve akan menolak yang tidak cukup (B7).
- **Batalkan persetujuan** (Filament, hanya untuk status approved): `used = max(0, used − total)`, `remaining += total`, status menjadi `cancelled`, `cancelled_at = now()`.
- **Observer `LeaveType`:**
  - `created`: buat saldo tahun ini untuk **semua** user, dengan `quota_days` dari jenis.
  - `updated` (jika `quota_days` berubah): untuk **semua** saldo jenis itu (semua tahun), `quota_days` = baru dan `remaining_days += selisih`.
  - `deleting`: hapus semua saldo jenis itu **dan semua pengajuan** jenis itu, termasuk yang sudah disetujui (B9).
- **Create user** (Filament): buat saldo tahun ini untuk semua jenis cuti.

### 5.6 Rekap bulanan (`GET /api/attendance/summary`)

Periode: tanggal 1 sampai akhir bulan.

| Kunci | Rumus |
|---|---|
| `total_present` | jumlah absensi user di periode, semua status |
| `on_time` | jumlah absensi `status = on_time` |
| `late` | jumlah absensi `status = late` |
| `late_minutes` | jumlah `late_minutes` |
| `work_minutes` | jumlah `work_duration_minutes` |
| `by_work_mode.wfo/wfh/wfa` | jumlah per `work_mode` |
| `approved_leave_days` | jumlah `total_days` pengajuan **disetujui** yang beririsan dengan periode. Tidak dipotong ke bulan tersebut (B8) |

Status `absent` (alpa) tidak pernah dihitung. Tidak ada proses yang menandainya (B19).

### 5.7 Pengaruh setting aplikasi (`app_settings`)

| Setting | Default | Dampak di server |
|---|---|---|
| `maintenance_mode` / `maintenance_message` | false | check-in dan check-out ditolak (503). Pre-check menambah blocker. `can_check_out = false` |
| `wfh_enabled` | true | false → hanya WFO |
| `attendance_photo_required` | false | foto wajib untuk check-in **dan** check-out |
| `wfh_photo_required` | true | foto wajib untuk check-in remote. **Tidak** berlaku untuk check-out (B4) |
| `wfh_notes_required` | true | catatan wajib untuk check-in remote |
| `block_mock_location` | true | tolak `is_mock_location = true` (check-in dan check-out) |
| `location_accuracy_tolerance_meters` | 50 | **hanya dikirim ke klien**, tidak ditegakkan server (B17) |
| `map_default_zoom`, `map_tile_url`, `map_attribution` | 17, OSM | hanya untuk peta klien |
| `force_update`, `*_latest_version`, `*_min_version` | false, kosong | hanya informasi ke klien. Server tidak memblokir request |
| `app_name`, `logo_*`, `favicon_path`, `login_banner_path`, warna, kontak | — | branding saja |

---

## 6. Panel admin (Filament)

Akses panel (`User::canAccessPanel`): role `admin` atau `manager`.

| Area | Fungsi | Aksi khusus dan aturan |
|---|---|---|
| **Dashboard** (`Dashboard`) | ringkasan | widget di bawah |
| `DashboardStatsWidget` | statistik | jumlah pegawai, jabatan, departemen, shift; lembur disetujui bulan ini; cuti disetujui bulan ini (berdasarkan `approved_at`); absensi lengkap bulan ini |
| `AttendanceChartWidget` | grafik | jumlah absensi per hari, 7 hari terakhir (hanya yang punya `time_in`) |
| `LatestAttendanceWidget` | tabel | absensi terbaru |
| `PendingApprovalsWidget` | tabel | pengajuan cuti `pending` |
| `PendingOvertimeWidget` | tabel | lembur `pending` |
| **Absensi** (`Attendances`) | CRUD | edit dan hapus. Export CSV dan PDF. Edit tidak menghitung ulang `late_minutes`, durasi, atau `status` |
| **Laporan Absensi** (`LaporanAbsensi`) | laporan | filter tanggal dan kantor; export PDF dan CSV. Kolom "Status" dihitung dari ada/tidaknya jam masuk dan pulang, **bukan** dari kolom `status` (B21) |
| **Kantor** (`Companies`) | CRUD | koordinat, radius (km), logo, `is_active`. Simpan memicu flush cache geofence |
| **Departemen** (`Departemens`), **Jabatan** (`Jabatans`) | CRUD | — |
| **Shift Kerja** (`ShiftKerjas`) | CRUD | tidak ada UI untuk `shift_assignments` (B20) |
| **Hari Libur** (`Holidays`) | CRUD | tambah cepat libur nasional. Generate akhir pekan. Set/unset resmi (**admin dan hr**). Hapus massal (**admin dan hr**) |
| **Hari Libur Nasional** (`PublicHolidays`) | CRUD tabel `holidays` | sama dengan Holidays, tampilan terpisah |
| **Akhir Pekan** (`Weekends`) | daftar `holidays` bertipe weekend | generate akhir pekan (semua user panel). Hapus massal (**admin dan hr**) |
| **Jenis Cuti** (`LeaveTypes`) | CRUD | memicu `LeaveTypeObserver` (5.5) |
| **Saldo Cuti** (`LeaveBalances`) | edit, hapus | — |
| **Pengajuan Cuti** (`Leaves`) | lihat, edit, approve, reject, revoke, hapus | Edit hanya untuk pending. **Approve, reject, revoke: hanya admin dan hr** (bukan manager; lihat B22). Hapus massal: admin dan hr |
| **Lembur** (`Overtimes`) | CRUD, ubah status, export | Ubah status menjadi `approved` atau `rejected` mengisi `approved_at` dan `approved_by`, lalu mengirim FCM (B1). Export PDF dan Excel |
| **Pengguna** (`Users`) | CRUD | create: membuat saldo cuti tahun ini untuk semua jenis. Aksi massal "Ubah Mode Kerja" (tanpa pembatasan role di kode) |
| **Catatan** (`Notes`) | CRUD | — |
| **Pengaturan Aplikasi** (`PengaturanAplikasi`) | branding, kebijakan presensi, maintenance | **Hanya role admin.** Simpan memicu flush cache `app_settings` |
| **Login** (`Auth\Login`) | login panel | judul "Sign in to Absensi DevTech" |

---

## 7. Command, job, dan integrasi

| Komponen | Keterangan | Migrasi |
|---|---|---|
| `holidays:generate-weekends {year?}` | generate baris `holidays` untuk akhir pekan. Manual, tidak dijadwalkan | Ya |
| `db:baseline-migrations` | utilitas sekali pakai untuk menyelaraskan tabel `migrations` saat upgrade DB lama | Tidak |
| `inspire` (`routes/console.php`) | contoh bawaan Laravel | Tidak |
| Scheduler | **tidak ada** | — |
| Queue / job (`ShouldQueue`) | **tidak ada** | — |
| Email | tidak ada `Mailable` di kode aplikasi. Reset password Fortify memakai email. Paket `resend/resend-laravel` terpasang. Webhook `POST /resend/webhook` terdaftar | Perlu keputusan (S1) |
| FCM (Firebase, `kreait/laravel-firebase`) | hanya dikirim dari Filament saat status lembur diubah ke approved atau rejected (`EditOvertime::afterSave`). Gagal (B1) | Perlu dibangun ulang bila masih dibutuhkan |
| Export file | DomPDF (laporan absensi, laporan lembur), CSV (absensi), Excel (lembur, `ListOvertimes::exportToExcel`) | Tidak, kecuali dibutuhkan API |
| Auth web Fortify | `/login`, `/register`, `/forgot-password`, `/reset-password`, `/two-factor-challenge`, `/user/*` (23 route). Session berbasis cookie | Perlu keputusan (S1) |
| Sanctum CSRF | `/sanctum/csrf-cookie` | Tidak |
| Ignition | `_ignition/*` (paket `require-dev`). Hanya ada jika dev dependencies terpasang | Pastikan produksi `--no-dev` (S6) |

---

## 8. Skema database

Database: **MySQL/MariaDB** (`DB_CONNECTION=mysql`). Skema di bawah adalah **kondisi final** setelah semua migration (termasuk `2026_09_02_*`).

Konvensi: `PK` = primary key. `FK→tabel` dengan aksi `CASCADE` (hapus anak ikut terhapus) atau `SET NULL` (kolom jadi null). `UQ` = unique.

### 8.1 Tabel domain

**`users`**
- `id` PK, `name`, `email` UQ, `email_verified_at` (null), `password` (bcrypt), `password_changed_at` (null), `remember_token`.
- Fortify: `two_factor_secret`, `two_factor_recovery_codes` (TEXT, null), `two_factor_confirmed_at` (null).
- `phone` (null), `role` (string, default `employee`; nilai yang dipakai kode: `admin`, `manager`, `hr`, `employee`), `work_mode` (string, default `wfo`; `wfo`|`wfh`|`wfa`).
- `position`, `department` (teks lama, null; masih dikirim di respons).
- `jabatan_id` FK→`jabatans` SET NULL. `departemen_id` FK→`departemens` SET NULL. `shift_kerja_id` FK→`shift_kerjas` SET NULL. `company_id` FK→`companies` SET NULL.
- `face_embedding` (TEXT, null), `image_url` (null), `fcm_token` (null).
- `created_at`, `updated_at`.
- Index: `role`, `work_mode`.

**`companies`**
- `id` PK, `name`, `email`, `address`.
- `latitude` DECIMAL(10,7) NOT NULL, `longitude` DECIMAL(10,7) NOT NULL, `radius_km` DECIMAL(6,2) NOT NULL.
- `attendance_type` (string, default `location_based_only`, null). `is_active` BOOL default true (index `companies_is_active_index`). `logo_path` (null). Timestamps.

**`jabatans`**, **`departemens`**: `id`, `name`, `description` (TEXT, null), timestamps.

**`shift_kerjas`**
- `id`, `name`, `start_time` TIME, `end_time` TIME.
- `is_cross_day` BOOL default false. `grace_period_minutes` INT default 10. `is_active` BOOL default true. `description` (TEXT, null). Timestamps.

**`shift_assignments`**
- `id`, `user_id` FK→`users` CASCADE, `shift_id` FK→`shift_kerjas` CASCADE, `date` DATE, `status` (string, default `scheduled`), `notes` (TEXT, null), timestamps.
- UQ `(user_id, date)`. Index `(date, shift_id)`, index `status`.

**`attendances`**
- `id` PK, `user_id` FK→`users` CASCADE, `shift_id` FK→`shift_kerjas` SET NULL (null), `company_id` FK→`companies` SET NULL (null).
- `date` DATE, `time_in` TIME, `time_out` TIME (null).
- `latlon_in` VARCHAR (format `"lat,lng"`), `latlon_out` VARCHAR (null).
- `photo_in`, `photo_out` VARCHAR (null). `notes_in`, `notes_out` TEXT (null). `address_in`, `address_out` VARCHAR(500) (null).
- `distance_in_meters`, `distance_out_meters` UINT (null).
- `is_mock_location` BOOL default false. `device_info` VARCHAR (null).
- `status` VARCHAR default `on_time` (`on_time`|`late`|`absent`).
- `work_mode` ENUM(`wfo`,`wfh`,`wfa`) default `wfo`.
- `is_weekend`, `is_holiday`, `holiday_work` BOOL default false.
- `late_minutes`, `early_leave_minutes` UINT default 0. `work_duration_minutes` UINT (null).
- Timestamps.
- **UQ `(user_id, date)`**: inilah yang mencegah check-in ganda. Index `(date, status)`, `(company_id, date)`, `work_mode`.

**`holidays`**
- `id`, `date` DATE **UQ**, `name`, `type` ENUM(`national`,`company`,`weekend`) default `national`, `is_official` BOOL default false, timestamps.

**`leave_types`**
- `id`, `name` **UQ**, `quota_days` INT, `is_paid` BOOL default true, timestamps.

**`leave_balances`**
- `id`, `employee_id` FK→`users` CASCADE, `leave_type_id` FK→`leave_types` CASCADE, `year` YEAR.
- `quota_days`, `used_days`, `remaining_days`, `carry_over_days` INT default 0. `last_updated` TIMESTAMP (null). Timestamps.
- UQ `(employee_id, leave_type_id, year)`.

**`leaves`**
- `id`, `employee_id` FK→`users` CASCADE, `leave_type_id` FK→`leave_types` CASCADE.
- `start_date`, `end_date` DATE, `total_days` INT.
- `reason` TEXT (null).
- Lampiran: `attachment_url`, `attachment_name` VARCHAR (null), `attachment_mime` VARCHAR(100) (null), `attachment_size` UINT (null).
- `status` ENUM(`pending`,`approved`,`rejected`,`cancelled`) default `pending`.
- `approved_by` FK→`users` SET NULL (null). `approved_at`, `cancelled_at` TIMESTAMP (null). `notes` TEXT (null). Timestamps.
- Index `(employee_id, status)`, `(start_date, end_date)`, `status`.

**`overtimes`**
- `id`, `user_id` FK→`users` CASCADE, `date` DATE, `start_time` TIME, `end_time` TIME (null).
- `reason` TEXT (null), `document` VARCHAR (null, path relatif).
- `status` ENUM(`pending`,`approved`,`rejected`) default `pending`.
- `notes` TEXT (null), `approved_at` TIMESTAMP (null), `approved_by` FK→`users` SET NULL (null). Timestamps.
- Index `(user_id, date)`, `status`.

**`notes`**: `id`, `user_id` FK→`users` CASCADE, `title`, `note` TEXT, timestamps.

**`app_settings`** (satu baris, singleton)
- `id`. Branding: `app_name` (default `Absensi`), `app_short_name`, `tagline`, `logo_path`, `logo_dark_path`, `favicon_path`, `login_banner_path`, `primary_color` (default `#2563eb`), `secondary_color`, `company_name`, `support_email`, `support_phone` (32), `website`, `address` (TEXT).
- Versi: `android_latest_version`, `android_min_version`, `ios_latest_version`, `ios_min_version` (VARCHAR 20), `force_update` BOOL default false.
- Maintenance: `maintenance_mode` BOOL default false, `maintenance_message` TEXT.
- Presensi: `attendance_photo_required` BOOL default false. `wfh_enabled` BOOL default true. `wfh_photo_required` BOOL default true. `wfh_notes_required` BOOL default true. `block_mock_location` BOOL default true. `location_accuracy_tolerance_meters` USMALLINT default 50.
- Peta: `map_default_zoom` UTINYINT default 17, `map_tile_url`, `map_attribution`.
- Timestamps.

**`personal_access_tokens`** (Sanctum)
- `id`, `tokenable_type`, `tokenable_id` (morph, index), `name`, `token` VARCHAR(64) **UQ** (sha256 hex), `abilities` TEXT (null), `last_used_at` (null), `expires_at` (null), timestamps.

### 8.2 Tabel framework (tidak wajib di Rust)

- `cache`, `cache_locks`: cache Laravel (lihat 2.6).
- `jobs`, `job_batches`, `failed_jobs`: queue. Tidak ada job aktif.
- `sessions`: session web (Filament dan Fortify). FK `user_id` → `users` CASCADE.
- `password_reset_tokens`: reset password Fortify.
- `migrations`: pencatatan migration Laravel.

### 8.3 Tabel yang sudah dihapus. Jangan dibuat ulang

Dihapus oleh `2026_09_02_000100_drop_legacy_tables`: `jabatan_user`, `departemen_user`, `shift_kerja_user` (datanya sudah dipindah ke kolom `users`), `permissions`, `qr_absens`.

Dokumen `README.md` bagian "Database Schema" masih menyebut `permissions` dan `qr_absens`. Itu sudah usang.

---

## 9. Temuan: keamanan, bug, dan inkonsistensi

Setiap temuan sudah dicek di kode (dan beberapa dengan `route:list`). Kolom **Rust** berisi saran: **pertahankan** (karena klien Flutter bergantung padanya), **perbaiki**, atau **putuskan**.

### 9.1 Keamanan dan privasi

| ID | Tingkat | Temuan | Lokasi | Saran Rust |
|---|---|---|---|---|
| **S1** | **Tinggi** | Registrasi publik aktif. `POST /register` (Fortify) membuat user tanpa persetujuan admin dan tanpa role khusus. Akun itu bisa login ke `/api/login` lalu presensi. Jika belum punya kantor, user bisa presensi di kantor mana pun yang lolos GPS. | `config/fortify.php` (`Features::registration()`), `app/Actions/Fortify/CreateNewUser.php` | **Putuskan.** Nonaktifkan registrasi atau buat akun hanya oleh admin |
| **S2** | **Tinggi** | Foto presensi dan lampiran cuti (bisa berisi dokumen pribadi) disimpan di disk `public`. Siapa pun yang tahu URL bisa membukanya tanpa login. Pola path mudah ditebak (`userId` + timestamp). | `config/filesystems.php` (`visibility = public`), `AttendanceService::storePhoto`, `LeaveService::storeAttachment` | **Perbaiki.** Simpan di storage privat. Sajikan lewat endpoint ber-auth atau signed URL |
| **S3** | Sedang | `face_embedding` (data biometrik) dikirim di login, `/me`, dan `/api-user/{id}`. `fcm_token` ikut dikirim. Manager dan HR bisa membuka profil user lain lewat `/api-user/{id}`. | `UserResource`, `UserController@getUserId` | **Putuskan.** Batasi field. Pertimbangkan menghapus `face_embedding` dari respons |
| **S4** | Sedang | Endpoint lembur membocorkan pesan exception internal ke klien (`'error' => $th->getMessage()`). | `OvertimeController` (tiga method) | **Perbaiki.** Jangan kirim detail error |
| **S5** | Sedang | Token Sanctum tidak pernah kedaluwarsa. Token hilang di perangkat tetap berlaku sampai logout manual. | `config/sanctum.php` (`expiration = null`) | **Putuskan.** Tentukan masa berlaku. Pertimbangkan rotasi |
| **S6** | Rendah | Paket `spatie/laravel-ignition` hanya `require-dev`, tetapi route `_ignition/*` (alat debug, termasuk `execute-solution`) ikut terdaftar saat paket terpasang. | `composer.json`, `route:list` | Pastikan deploy memakai `composer install --no-dev` dan `APP_DEBUG=false` |
| **S7** | Sedang | Approver bisa menyetujui atau menolak **cutinya sendiri**. Tidak ada cek `employee_id != approver`. | `LeaveController@approve`, `LeaveController@reject`, `LeavesTable` (Filament) | **Perbaiki.** Tolak jika approver = pemilik pengajuan |

### 9.2 Bug dan perilaku yang salah

| ID | Tingkat | Temuan | Lokasi | Saran Rust |
|---|---|---|---|---|
| **B1** | **Tinggi** | Approve lembur di Filament memanggil `Notification::create(...)`. Kelas `Filament\Notifications\Notification` hanya punya `make()` (`vendor/filament/notifications/src/Notification.php`). Panggilan ini kemungkinan error **setelah status sudah tersimpan**. Selain itu, `$user->fcm_token` null tidak dicek sebelum dikirim. **Belum diuji.** | `EditOvertime::afterSave` | **Perbaiki.** Reproduksi dulu di admin. Jika benar, kirim FCM dengan benar dan cek token null |
| **B2** | **Tinggi** | Route `api-notes/{api_note}` untuk show, update, destroy terdaftar, tetapi method tidak ada di controller. Diperkirakan menghasilkan 500 (dari kode, belum dijalankan). | `routes/api.php` (apiResource), `NoteController` | **Perbaiki.** Implementasi dengan cek kepemilikan. Atau hapus route yang tidak dipakai |
| **B3** | Sedang | Rate limit login di aplikasi melempar `ValidationException` dengan status 429. Handler global mengubah semua `ValidationException` menjadi 422. Klien menerima **422**, bukan 429. **Belum diuji**, tetapi dibaca dari kode. | `LoginRequest::ensureIsNotRateLimited`, `bootstrap/app.php` | **Putuskan.** Pilih 429 dan terapkan konsisten |
| **B4** | Sedang | Check-out tidak memakai `wfh_photo_required`. Foto untuk WFH/WFA saat pulang hanya mengikuti `attendance_photo_required`. | `AttendanceService::checkOut` (argumen `(bool) $settings->attendance_photo_required`) | **Putuskan.** Samakan dengan check-in, atau dokumentasikan sebagai aturan |
| **B5** | Sedang | Check-out melewati cek radius jika tidak ada kantor yang tersedia. Check-in menolak dengan 422. | `AttendanceService::checkOut` (kondisi `companiesFor()->isNotEmpty()`) | **Perbaiki.** Samakan dengan check-in |
| **B6** | Sedang | Absensi lintas hari. `today`, `is-checkin`, dan pre-check hanya melihat absensi hari ini. Jika absensi kemarin belum pulang, check-in hari ini tetap berhasil. Check-out berikutnya menutup absensi **hari ini**, sehingga absensi kemarin tetap terbuka. | `AttendanceService::findTodayAttendance`, `checkIn`, `checkOut` | **Perbaiki.** Gunakan `findOpenAttendance` juga di status dan check-in |
| **B7** | Sedang | Saldo cuti hanya dicek saat approve, bukan saat pengajuan. Beberapa pengajuan pending bisa melebihi sisa. | `LeaveService::create` vs `approve` | **Putuskan.** Ini bisa desain yang disengaja |
| **B8** | Sedang | `approved_leave_days` di rekap menjumlahkan `total_days` penuh dari pengajuan yang beririsan, tidak dipotong ke bulan tersebut. | `AttendanceService::monthlySummary` | **Perbaiki** jika rekap harus per bulan |
| **B9** | Sedang | Menghapus jenis cuti juga menghapus **semua pengajuan** jenis itu, termasuk yang sudah disetujui. Riwayat hilang. | `LeaveTypeObserver::deleting` | **Putuskan.** Sebaiknya dilarang jika sudah ada pengajuan |
| **B10** | Rendah | Perubahan `quota_days` jenis cuti mengubah `remaining_days` di **semua tahun**, bukan hanya tahun berjalan. | `LeaveTypeObserver::updated` | Verifikasi maksud. Biasanya cukup tahun berjalan |
| **B11** | Rendah | `end-overtime` tidak memeriksa tanggal. Lembur kemarin yang belum diakhiri bisa ditutup hari ini. Status direset ke `pending`. | `OvertimeController@endOvertime` | Batasi ke lembur hari ini. Pertahankan reset status |
| **B12** | Rendah | `overtime-status` mengirim pesan "menunggu persetujuan" walaupun lembur sudah `approved` atau `rejected`. | `OvertimeController@checkTodayOvertimeStatus` | Sesuaikan pesan dengan `status` |
| **B13** | Rendah | `/api/overtimes?month=` tidak memvalidasi bulan dengan baik. `2024-13` diterima dan hasilnya kosong. Tidak ada paginasi. | `OvertimeController@index` | Validasi 01–12. Tambah paginasi |
| **B14** | Rendah | `start-overtime` tidak mengembalikan id. Klien harus memanggil `overtime-status` untuk tahu id. | `OvertimeController@startOvertime` | Pertahankan (kompatibilitas), atau tambahkan `data` |
| **B15** | Rendah | `overtimes.document` disimpan sebagai path relatif, sedangkan resource lain mengembalikan URL. | `OvertimeController` (model mentah) | Kembalikan URL |
| **B16** | Rendah | Lembur memakai envelope berbeda (tanpa `success`), `Auth::user()` manual, dan tidak memakai `ApiResponse`. | `OvertimeController` | Samakan ke envelope, atau pertahankan format lama untuk kompatibilitas |
| **B17** | Rendah | `accuracy` divalidasi tetapi tidak dipakai. `location_accuracy_tolerance_meters` dikirim ke klien tetapi tidak ditegakkan server. `attendance_type` di kantor tidak dipakai logika mana pun. | `CheckInRequest`, `AttendanceService::preCheck`, `companies.attendance_type` | **Putuskan.** Tegakkan atau hapus |
| **B18** | Rendah | `is_official` tidak memengaruhi perhitungan. Semua baris `holidays` dianggap libur. | `WorkdayCalculator::isHoliday` | Sesuai desain? Dokumentasikan |
| **B19** | Rendah | Status `absent` (alpa) tidak pernah ditulis. Tidak ada job penandaan alpa. Rekap tidak menghitung alpa. | `Attendance::STATUS_ABSENT` | Putuskan apakah alpa perlu dihitung |
| **B20** | Rendah | `ShiftResolver` tidak mengecek `shift_kerjas.is_active`. Shift nonaktif tetap berlaku. `shift_assignments` tidak punya UI admin dan hanya bisa diisi lewat database. | `ShiftResolver::resolve`, `ShiftAssignment` | Tambahkan cek `is_active`. Putuskan UI untuk assignment |
| **B21** | Sedang | Laporan Absensi di Filament menghitung "Status" dari jam masuk dan pulang, bukan dari kolom `status`. Keterlambatan tidak terlihat di laporan. | `app/Filament/Pages/LaporanAbsensi.php` | Pakai kolom `status` |
| **B22** | Rendah | Dua aturan approval berbeda. API: `admin`, `manager`, `hr`. Filament: `admin`, `hr`. Manager tidak bisa approve dari panel, tetapi bisa dari API. | `LeaveController::isApprover`, `LeavesTable` | **Putuskan** role mana yang berhak approve |
| **B23** | Rendah | Controller web lama (`app/Http/Controllers/AttendanceController.php`, `CompanyController.php`, `UserController.php`) tidak terdaftar di route. Kode mati. | `app/Http/Controllers/*.php` | Jangan dimigrasi. Hapus setelah cutover |
| **B24** | Info | `users.position` dan `users.department` (teks) masih dikirim, padahal yang dipakai adalah `jabatan_id` dan `departemen_id`. | `UserResource` | Pertahankan (kompatibilitas) |

---

## 10. Data dan berkas yang perlu dipindahkan

1. **Database MySQL.** Skema final ada di bagian 8. Selama masa transisi, migration Laravel tetap menjadi pemilik skema sampai cutover.
2. **Storage `storage/app/public/`.** Berisi `attendances/`, `leave-attachments/`, `overtime_documents/`, `images/users/`, logo kantor, dan aset `app_settings`. Pindahkan agar URL lama tetap valid (`/storage/...`).
3. **Token Sanctum dan hash password.** Tabel `personal_access_tokens` dan kolom `users.password` (bcrypt) kompatibel. User tidak perlu login ulang setelah cutover.
4. **`database/sql/presensi-susulan-2026.sql`** (belum di-commit, `git status`: `?? database/sql/`):
   - Berisi 602 baris absensi susulan Januari–September 2026 untuk user_id 3–8 (6 pegawai).
   - Memakai ID eksplisit dan dibungkus transaksi.
   - Dibuat sebagai pengisian data, bukan bagian dari migration.
5. **`database/sql/rapikan-id-attendances.sql`:**
   - Menomori ulang **semua** ID `attendances` menjadi 1..N.
   - **Berisiko.** ID absensi berubah. Jika klien atau sistem lain menyimpan ID lama, referensinya rusak.
   - Jalankan hanya sekali, setelah backup, dan hanya setelah file susulan. Rust tidak membutuhkannya.
6. **Pengaturan (`app_settings`) dan kantor (`companies`).** Pastikan koordinat dan radius sudah benar sebelum cutover. Rust membaca data ini langsung.

---

## 11. Urutan migrasi yang disarankan

Pola yang disarankan: **strangler**. Rust menerima `/api/*` lewat reverse proxy. Route lain (Filament, Fortify) tetap di Laravel. Database dipakai bersama.

| Fase | Cakupan | Kriteria selesai |
|---|---|---|
| **0. Kontrak** | rekam respons Laravel untuk setiap endpoint dengan fixture (user, kantor, shift, libur) | tes "golden" bisa membandingkan respons Laravel dan Rust. Waktu harus bisa di-inject (jangan pakai jam sistem) |
| **1. Baca saja** | `app-settings`, `company`, `companies`, `leave-types`, `leave-balance`, `attendance/history`, `summary`, `pre-check`, `locations`, `today`, `is-checkin`, `api-attendances`, `overtime-status`, `overtimes`, `leaves` (GET), `api-notes` GET, `api-user/{id}`, `me`, `user` | semua bentuk respons identik dengan Laravel |
| **2. Auth** | `login`, `logout`, `logout-all`, `update-fcm-token`, `api-user/update-password`, `change-password` | token lama tetap valid. Rate limit berfungsi. Keputusan B3 dan S5 sudah diterapkan |
| **3. Presensi tulis** | `check-in`, `check-out` (dan alias), `update-profile` (face), `api-user/edit` | semua aturan di 4.3 dan 5.1–5.3 terbukti sama. Foto tersimpan sesuai S2 |
| **4. Cuti tulis** | `POST`/`PUT` leaves, `cancel`, `approve`, `reject` | saldo terkunci saat approve (transaksi). Keputusan S7, B7, B9 sudah diterapkan |
| **5. Lembur dan catatan** | `start-overtime`, `end-overtime`, `api-notes` POST, implementasi show/update/destroy | B2 diperbaiki. Format lama dipertahankan |
| **6. Command dan FCM** | `holidays:generate-weekends`, pengiriman FCM | FCM berfungsi (B1 sudah diperiksa) |
| **7. Cutover** | arahkan proxy `/api/*` ke Rust. Filament tetap di Laravel | tidak ada perbedaan di tes golden. Monitoring 500 dan latency |

**Saran teknologi (opsional):** `axum` (HTTP), `tokio`, `sqlx` (MySQL), `serde`, `chrono` + `chrono-tz` (zona `Asia/Jakarta`), `sha2` (hash token), `bcrypt` (verifikasi `$2y$`), `tower-http` (static file), `tower_governor` atau sejenis untuk rate limit. Multipart: `axum` `Multipart`.

---

## 12. Keputusan yang dibutuhkan sebelum mulai

Berikut keputusan yang memengaruhi desain Rust. Jawaban dibutuhkan sebelum fase 2 dan 3:

1. **S1:** registrasi publik (`/register`) tetap aktif atau dimatikan?
2. **S2:** foto presensi dan lampiran cuti boleh tetap publik, atau harus privat?
3. **S7 dan B22:** siapa yang boleh approve cuti (admin, manager, hr)? Boleh approve cuti sendiri?
4. **B3:** rate limit login mengembalikan 429 atau 422?
5. **B4 dan B5:** aturan foto WFH saat pulang, dan check-out tanpa kantor aktif?
6. **B7:** pengajuan cuti boleh melebihi saldo saat pengajuan, atau dibatasi?
7. **B9:** jenis cuti yang sudah dipakai boleh dihapus?
8. **Bentuk respons lama (bagian 2.2):** pertahankan semuanya, atau sebagian boleh dihapus setelah semua Flutter diperbarui?
9. **Filament:** tetap di Laravel (disarankan untuk sekarang), atau dibangun ulang?

---

## 13. Lampiran: file sumber

| Area | File |
|---|---|
| Route | `routes/api.php`, `routes/web.php`, `routes/console.php` |
| Controller API | `app/Http/Controllers/Api/{Attendance,Auth,Company,Leave,Note,Overtime,User,AppSetting}Controller.php` |
| Service | `app/Services/AttendanceService.php`, `GeofenceService.php`, `LeaveService.php`, `ShiftResolver.php` |
| Helper | `app/Support/{ApiResponse,WorkdayCalculator}.php` |
| Request validasi | `app/Http/Requests/Api/*.php` |
| Resource (respons) | `app/Http/Resources/*.php` |
| Model | `app/Models/*.php` |
| Exception | `app/Exceptions/{BusinessRule,Attendance,Leave}Exception.php`, `bootstrap/app.php` (handler) |
| Observer | `app/Observers/LeaveTypeObserver.php` |
| Command | `app/Console/Commands/{GenerateWeekends,BaselineMigrations}.php` |
| Fortify | `app/Providers/FortifyServiceProvider.php`, `app/Actions/Fortify/*.php`, `config/fortify.php` |
| Filament | `app/Filament/**` (resource, halaman, widget), `app/Providers/Filament/AdminPanelProvider.php` |
| Konfigurasi | `config/{app,sanctum,filesystems,fortify,cache,database}.php`, `composer.json` |
| Migration | `database/migrations/*.php` (19 file; `2026_09_02_*` adalah penyesuaian terbaru) |
| Data SQL | `database/sql/presensi-susulan-2026.sql`, `database/sql/rapikan-id-attendances.sql` |
