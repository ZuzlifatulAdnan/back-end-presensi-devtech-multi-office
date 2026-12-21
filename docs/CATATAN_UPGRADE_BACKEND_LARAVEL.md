# Catatan Upgrade Backend Laravel — Presensi DevTech

- **Tanggal:** 2026-12-20
- **Repo backend:** `laravel-absensi-backend-final`
- **Sifat:** catatan kerja. Dokumen ini tidak mengubah kode backend.
- **Sumber:** setiap item dicek langsung di kode. Temuan lengkap (S1–S7, B1–B24) ada di `docs/migrasi-rust-backend.md` bagian 9. Catatan ini memilih yang dikerjakan di Laravel dan urutannya.

---

## 1. Versi saat ini

Dibaca dari `composer.json` dan `composer.lock`.

| Komponen | Versi | Catatan |
|---|---|---|
| PHP | `^8.3` | |
| Laravel framework | 12.34.0 | |
| Laravel Sanctum | 4.2.0 | Token API tanpa masa berlaku (lihat A1) |
| Filament | 4.1.9 | Panel admin di `/admin` |
| Laravel Fortify | 1.31.1 | Registrasi publik masih aktif (lihat A3) |
| kreait/laravel-firebase | 6.1.0 | Notifikasi FCM |
| barryvdh/laravel-dompdf | 3.1.1 | |
| endroid/qr-code | 5.1.0 | Fitur QR belum tersambung ke app |
| PHPUnit | 11.5.42 | Ada 6 file test di `tests/` |
| laravel/boost | `dev-main` | Belum dipin ke rilis (lihat A6) |

Repo backend punya perubahan yang belum di-commit: `database/sql/` dan `docs/migrasi-rust-backend.md`.

---

## 2. Rencana kerja

Urutannya penting. Item di tahap B punya dampak langsung ke aplikasi Flutter. Tahap A dan D bisa dikerjakan tanpa koordinasi.

### Tahap A — Keamanan dan konfigurasi (tidak mengubah kontrak)

- [x] **A1. Masa berlaku token Sanctum (S5).** `config/sanctum.php:49` berisi `expiration => null`, jadi token yang hilang dari perangkat berlaku selamanya. Tentukan masa berlaku, misalnya 30 hari. Pastikan logout menghapus token.
  - Dampak app: token kedaluwarsa menghasilkan 401. App belum menangani 401 secara global (respons non-200 hanya menjadi `Left`), jadi app perlu ditambah: hapus sesi lalu arahkan ke login.
  - Status: selesai di backend. Masa berlaku 30 hari, bisa diatur lewat `SANCTUM_TOKEN_EXPIRATION_MINUTES`. Sanctum mengecek `created_at` setiap request, jadi token yang sudah ada ikut kedaluwarsa tanpa migrasi. Logout sudah menghapus token. Tes: `ApiTokenExpiryTest`.
- [x] **A2. Pesan exception bocor ke klien (S4).** `OvertimeController` baris 71, 101, 146, dan 197 mengirim `'error' => $th->getMessage()`. Hapus field itu dan catat error di log server.
  - Dampak app: tidak ada, app membaca `message`.
  - Status: selesai. Field `error` dihapus dari 4 respons, dan error dicatat di log. App memang tidak membaca field `error`.
- [ ] **A3. Registrasi publik aktif (S1).** `config/fortify.php:147` memakai `Features::registration()`. Akun yang mendaftar sendiri bisa login ke `/api/login` lalu presensi. Matikan fitur ini, atau buat akun hanya lewat admin. Ini keputusan pemilik sistem.
  - Dampak app: tidak ada.
- [x] **A4. Approver bisa menyetujui cutinya sendiri (S7).** `LeaveController@approve` dan `@reject` tidak memeriksa `employee_id != approver`. Tolak bila approver sama dengan pemilik pengajuan.
  - Dampak app: respons 403. Pastikan app menampilkan pesannya.
  - Status: selesai. Aturan dipasang di `LeaveService`, jadi panel admin ikut terkena. Belum dicek apakah app menampilkan pesan 403. Tes: `LeaveApprovalRulesTest`.
- [ ] **A5. Konfigurasi deploy (S6).** Di produksi jalankan `composer install --no-dev --optimize-autoloader` dan set `APP_DEBUG=false`. Pastikan route `_ignition/*` tidak terdaftar, lalu cek dengan `php artisan route:list`.
  - Status: belum di server produksi. Di lokal, `_ignition/*` terdaftar karena `spatie/laravel-ignition` ada di `require-dev`. Dengan `--no-dev`, route itu seharusnya tidak ada.
- [ ] **A6. Pin `laravel/boost`.** Saat ini `dev-main`, sehingga build tidak bisa direproduksi. Pindahkan ke rilis bertag. Ini dependensi dev, jadi risikonya kecil.
  - Status: belum. Mengubah `composer.json` butuh persetujuan (CLAUDE.md).

### Tahap B — Data pribadi dan berkas (butuh koordinasi dengan app)

- [ ] **B1. Kurangi field di `UserResource` (S3).** `app/Http/Resources/UserResource.php` baris 36–37 mengirim `face_embedding` dan `fcm_token`. Field `face_embedding` tidak boleh dihapus sebelum C2 selesai, karena app memakai embedding untuk verifikasi wajah:
  - `lib/core/ml/face_engine_native.dart:139` membandingkan wajah langsung dengan `faceEmbedding` dari data login.
  - `lib/presentation/home/pages/attandences/face_capture_page.dart:117–118` memakai embedding untuk menentukan mode live. Jika embedding hilang, app diam-diam pindah ke mode foto saja. Verifikasi wajah mati tanpa error.
  - `fcm_token` juga ikut. Cek di app bahwa field ini tidak dibaca dari respons sebelum dihapus.
- [x] **B2. Batasi `GET /api/api-user/{id}` (S3).** `UserController@getUserId` mengizinkan manager dan HR membaca profil user mana pun. Batasi ke pemilik sendiri atau admin.
  - Dampak app: aman bila app hanya memanggil dengan id user yang sedang login. Itu dipakai di `lib/data/datasources/user_remote_datasource.dart:34`.
  - Status: selesai. Sudah dicek, app hanya memanggil `api-user/{id sendiri}`. Manager dan HR sekarang mendapat 403 untuk profil orang lain. Tes: `UserProfileAccessTest`.
- [ ] **B3. Pindahkan berkas presensi dan lampiran cuti ke disk privat (S2).**
  - Foto presensi disimpan di `attendances/Y/m/{userId}-{suffix}-{YmdHis}.ext` pada disk `public` (`AttendanceService::storePhoto`).
  - Lampiran izin/cuti dan dokumen lembur juga di disk `public` (`Leave.php:108`, `OvertimeController.php:56`).
  - Sajikan lewat endpoint ber-auth, misalnya `GET /api/attendances/{id}/photo`. Nama file yang bisa ditebak juga harus diganti dengan nama acak.
  - Dampak app: `Image.network` dan viewer lampiran perlu header `Authorization` atau URL baru. Perlu perubahan di `attendance_evidence_card.dart` dan `attachment_viewer_page.dart`.

### Tahap C — Fitur dan keamanan yang dibutuhkan app

- [ ] **C1. Endpoint libur.** Tambahkan `GET /api/holidays?from=YYYY-MM-DD&to=YYYY-MM-DD` dengan auth. Model `Holiday` punya `date`, `name`, `type` (national, company, weekend), dan `is_official`.
  - Dampak app: kecil. Planner pengingat sudah menerima daftar tanggal non-kerja (`planShiftReminders(nonWorkingDates:)`). Tinggal mengambil dari endpoint ini.
  - Keputusan: apakah libur dengan `is_official = false` ikut dilewati (lihat B18 di dokumen Rust).
- [ ] **C2. Verifikasi wajah di server (High).** Saat ini `AttendanceService` tidak memeriksa wajah sama sekali. Aturan wajah hanya ada di klien dan bisa dilewati. App juga belum mengirim hasil verifikasi (`_faceVerified`) ke server. Pilih salah satu desain:
  - (a) App mengirim embedding hasil capture, lalu server membandingkannya dengan `face_embedding` yang tersimpan. Threshold dan normalisasi harus sama dengan `face_engine_native.dart`.
  - (b) App mengirim flag verifikasi, lalu server menolak presensi tanpa flag. Ini lebih lemah karena flag bisa dipalsukan klien.
  - Prasyarat untuk B1.
- [ ] **C3. Status rate limit login (B3).** `LoginRequest::ensureIsNotRateLimited` melempar `ValidationException`, dan handler global mengubahnya menjadi 422. Pilih 429 atau 422, lalu dokumentasikan. Jika memilih 429, cek dulu penanganan status itu di `ApiClient`.
- [ ] **C4. Check-out tanpa kantor aktif (B5).** Check-out melewati cek radius saat tidak ada kantor. Check-in menolak dengan 422. Samakan keduanya.
- [ ] **C5. Aturan foto WFH saat pulang (B4).** Check-out memakai `attendance_photo_required`, bukan `wfh_photo_required`. Samakan dengan check-in, atau dokumentasikan sebagai aturan.
- [ ] **C6. Absensi lintas hari (B6).** `findTodayAttendance` hanya melihat absensi hari ini. Shift malam bisa membuat absensi kemarin tetap terbuka. Gunakan `findOpenAttendance` di status dan check-in. Ini penting karena app mendukung `is_cross_day`.

### Tahap D — Bug di Laravel dan Filament

- [x] **D1. Notifikasi approve lembur (B1).** `app/Filament/Resources/Overtimes/Pages/EditOvertime.php:54` memakai `Notification::create(...)`. Filament 4 hanya punya `make()`. Ganti dengan `Notification::make()->title(...)->body(...)->send()`, dan cek `fcm_token` null sebelum kirim FCM. Sudah direproduksi di `EditOvertimeNotificationTest` dan diperbaiki. Dua koreksi terhadap rencana ini: `Notification::make()` saja tidak cukup, karena payload FCM harus memakai `Kreait\Firebase\Messaging\Notification`. Push juga tidak pernah terkirim, karena `getOriginal('status')` sudah berisi status baru setelah save. Status awal sekarang diambil di `beforeSave`.
- [x] **D2. Route `api-notes` tanpa method (B2).** `routes/api.php:101` mendaftarkan `apiResource('/api-notes')`, tetapi `NoteController` tidak punya `show`, `update`, atau `destroy`. Implementasikan dengan cek kepemilikan, atau batasi ke `index` dan `store`.
  - Status: selesai, dibatasi ke `index` dan `store`. App tidak memakai endpoint lain. Tes: `ApiNoteRoutesTest`.
- [x] **D3. Laporan absensi salah (B21).** `app/Filament/Pages/LaporanAbsensi.php` menghitung status dari jam masuk dan pulang, bukan dari kolom `status`. Keterlambatan tidak tampil.
  - Status: selesai. `Attendance::presenceLabel()` dipakai di tabel, CSV, dan PDF. Urutan label: Tidak Masuk, Terlambat, Belum Pulang, Hadir. Jika terlambat tetapi belum pulang, yang tampil "Terlambat". Tes: `LaporanAbsensiTest`.
- [ ] **D4. Validasi lembur (B11–B13).** `end-overtime` tidak memeriksa tanggal. `overtime-status` menampilkan pesan "menunggu persetujuan" untuk lembur yang sudah disetujui. Parameter `month` tidak divalidasi (`2024-13` diterima). Tidak ada paginasi.
  - Status: sebagian. Sudah: validasi `month` (`OvertimeIndexRequest`), pesan untuk lembur yang disetujui atau ditolak, dan paginasi opsional lewat `page` atau `per_page` (respons lama tetap). Belum: aturan tanggal `end-overtime`. Perlu keputusan, karena shift malam bisa melewati tengah malam. Tes: `OvertimeApiTest`.
- [ ] **D5. Cuti dan rekap (B7–B10).** Rekap `approved_leave_days` tidak dipotong per bulan (B8). Menghapus jenis cuti menghapus pengajuan yang sudah disetujui (B9). Saldo hanya dicek saat approve (B7). Perlu keputusan, lihat bagian 4.

### Tahap E — Kebersihan repo

- [ ] **E1. `database/sql/rapikan-id-attendances.sql`** mengubah semua ID `attendances` menjadi 1..N. Jangan dijalankan tanpa backup dan keputusan. ID lama yang tersimpan di sistem lain akan rusak. File `presensi-susulan-2026.sql` adalah pengisian data. Jangan masukkan ke migration.
- [ ] **E2. Dokumentasi API tidak sesuai kode.** `API_DOCUMENTATION.md` mencantumkan `/api/check-qr` dan `/api/api-permissions`, padahal keduanya tidak ada di `routes/api.php`. Perbarui atau hapus. Fitur QR dan izin di app juga belum tersambung ke endpoint ini.
  - Status: sebagian. Sudah dihapus dari `API_DOCUMENTATION.md` dan `README.md`: `check-qr`, `api-permissions`, dan `api-notes/{id}` (GET, PUT, DELETE). `api-permissions` ternyata tidak ada di `API_DOCUMENTATION.md`, tetapi ada di README dan koleksi Postman. Koleksi Postman belum diubah.
- [ ] **E3. Controller web lama (B23).** `app/Http/Controllers/AttendanceController.php`, `CompanyController.php`, dan `UserController.php` tidak terdaftar di route. Hapus setelah dipastikan tidak dipakai.
- [ ] **E4. Test.** Dari 6 file test, belum ada test untuk aturan radius check-in, absen di hari libur, dan pembatasan approver cuti. Tambahkan saat mengerjakan A4, C2, dan C4.
  - Status: sebagian. Sudah untuk A1, A4, B2, D1, D2, D3, dan D4. Belum untuk radius check-in, absen hari libur, C2, dan C4.

---

## 3. Dampak ke aplikasi Flutter

| Perubahan backend | Dampak jika dikerjakan tanpa koordinasi | Perlu ubah app? |
|---|---|---|
| Hapus `face_embedding` dari respons (B1) | Verifikasi wajah berubah jadi foto saja tanpa error | Ya, setelah C2 selesai |
| Berkas privat (B3) | Foto bukti dan lampiran tidak tampil | Ya, tambah header Authorization atau URL baru |
| Masa berlaku token (A1) | Sesi berakhir setelah masa berlaku | Ya, app belum menangani 401 secara global. Tambahkan penanganan 401 (hapus sesi, arahkan ke login) |
| Endpoint `/api/holidays` (C1) | Pengingat masih dikirim pada hari libur | Ya, kecil: ambil daftar lalu kirim ke planner |
| Status 429 untuk login (C3) | App mungkin tidak mengenali status ini | Ya, cek `ApiClient` dulu |
| Pembatasan `api-user/{id}` (B2) | Profil orang lain tidak bisa dibaca | Tidak, bila app hanya memakai id sendiri |
| Hapus pesan exception (A2) | Tidak ada | Tidak |

---

## 4. Keputusan yang dibutuhkan

Pertanyaan ini sama dengan bagian 12 dokumen migrasi Rust.

1. **Registrasi publik (A3):** tetap aktif atau dimatikan?
2. **Berkas presensi dan cuti (B3):** harus privat? Rekomendasi: privat.
3. **Approver cuti (A4, D5):** role mana yang boleh approve, dan bolehkah approve cuti sendiri?
4. **Rate limit login (C3):** 429 atau 422?
5. **Foto WFH saat pulang dan check-out tanpa kantor (C4, C5):** samakan dengan check-in?
6. **Cuti (B7, B9):** pengajuan boleh melebihi saldo? Jenis cuti yang sudah dipakai boleh dihapus?
7. **Verifikasi wajah (C2):** desain (a) server membandingkan embedding, atau (b) flag dari klien?
8. **Libur non-resmi (C1):** ikut dilewati pengingat atau tidak?

---