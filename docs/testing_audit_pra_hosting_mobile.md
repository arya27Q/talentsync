# Panduan & Laporan Testing, Audit Keamanan, dan Kesiapan Pra-Hosting Mobile TalentSync

Dokumen ini merangkum evaluasi metodologi pengujian khusus aplikasi mobile **TalentSync** (Flutter Android, Flutter Web Admin Portal, dan Laravel RESTful API + MySQL), hasil eksekusi pengujian menyeluruh, temuan audit keamanan beserta perbaikannya, serta checklist final sebelum deployment ke **Railway**, **Vercel**, dan distribusi **APK Android**.

- **Commit Referensi:** `680f343` (branch `main`)
- **Target Deployment:** Laravel API + MySQL (Railway), Flutter Web Admin Portal (Vercel), Android Mobile App (Release APK)
- **Status Kesiapan:** Lulus seluruh pengujian otomatis, audit keamanan, dan verifikasi build rilis.

---

## 1. Evaluasi File Prompt 03 - 10 Khusus Aplikasi Mobile

Sebelum menjalankan pengujian, seluruh panduan di folder `docs/prompt-*.md` dievaluasi kecocokannya terhadap arsitektur mobile Flutter + Laravel API:

| File Panduan | Status untuk Mobile & Hosting | Analisis Teknis |
|---|---|---|
| `docs/prompt-03-temukan-celah-keamanan.md` | **Wajib & Diterapkan Penuh** | Sangat relevan untuk audit pre-launch backend Laravel (otentikasi, IDOR lintas peran, keamanan saldo Smart Escrow, upload file, CSV injection, CORS, rate limiting, dan audit dependensi). |
| `docs/prompt-04-debug-error-cepat.md` | **SOP Debugging (Bukan Test Suite)** | Berfungsi sebagai kerangka investigasi akar masalah saat error ditemukan, bukan skrip pengujian aplikasi. |
| `docs/prompt-05-e2e-test-playwright.md` | **Kurang Tepat Sasaran untuk Mobile** | Playwright dirancang untuk otomasi **Web (HTML DOM/CSS)**. TalentSync utamanya adalah **Aplikasi Mobile Flutter** yang merender UI lewat engine grafis (Impeller/Skia), sehingga Playwright tidak dapat menguji file APK Android secara native. Padanannya adalah pengujian E2E Backend API (PHPUnit) + Widget/Network Test Flutter + uji instalasi APK rilis di perangkat fisik/emulator. |
| `docs/prompt-06-bersihkan-refactor-dead-code.md` | **Sudah Dikerjakan** | Pembersihan 33 folder kosong, 49 `.gitkeep`, dan penataan subfolder controller (`Admin`, `Mentor`, `Msme`, `Student`, `Shared`) sudah selesai pada commit sebelumnya. |
| `docs/prompt-08-ubah-task-jadi-skill.md` | **Tidak Terkait Testing** | Ditujukan untuk dokumentasi reusable skill AI, bukan verifikasi fungsionalitas aplikasi. |
| `docs/prompt-10-skema-database-api-contract.md` | **Tahap Desain (Sudah Terlewati)** | Skema basis data dan kontrak REST API telah selesai diimplementasikan dan termigrasi penuh di Laravel. |

---

## 2. Peta 4 Pilar Pengujian Pra-Hosting TalentSync

Untuk memastikan aplikasi mobile siap dipakai di lingkungan nyata (bukan hanya di localhost/emulator), pengujian dibagi menjadi 4 pilar utama:

```text
+-----------------------------------------------------------------------------------+
|                     PETA TESTING PRA-HOSTING TALENTSYNC MOBILE                    |
+-----------------------------------------------------------------------------------+
| 1. UJI ALUR SEGITIGA EKOSISTEM (E2E 3 Peran + Admin Web)                          |
|    - UMKM buat tugas -> Mahasiswa lamar & submit -> Escrow cair -> Booking Mentor |
|    - Cash-out Mahasiswa & Mentor -> Approval / Refund oleh Admin Web              |
+-----------------------------------------------------------------------------------+
| 2. UJI KHAS MOBILE ANDROID (Device & Release Build Testing)                       |
|    - Build Release APK (R8/ProGuard), Responsive 360x640, Secure Session,         |
|      Label Aplikasi Android/Web, dan Resolusi URL Media HTTPS                     |
+-----------------------------------------------------------------------------------+
| 3. UJI KEAMANAN & INTEGRITAS BACKEND (Adaptasi Prompt 03)                         |
|    - Anti-IDOR lintas peran, proteksi pasca-escrow, wildcard login, upload file,  |
|      CSV injection, force logout, suspend defense-in-depth, & audit CVE Composer  |
+-----------------------------------------------------------------------------------+
| 4. UJI INFRASTRUKTUR HOSTING (Railway & Vercel Readiness)                         |
|    - Reverse proxy trustProxies, CORS berbasis env, config/route cache,           |
|      Dynamic API_BASE_URL (--dart-define), & public storage symlink               |
+-----------------------------------------------------------------------------------+
```

---

## 3. Hasil Eksekusi Pengujian Keseluruhan

Seluruh rangkaian pengujian eksisting maupun suite pengujian baru telah dijalankan dengan hasil **100% lulus**:

| Lapisan Pengujian | Hasil | Detail Cakupan |
|---|---|---|
| **Laravel PHPUnit (Eksisting + E2E & Security Baru)** | **33/33 lulus (645 assertions)** | 30 tes fitur/unit eksisting + 3 suite baru di `laravel_backend/tests/Feature/PreHostingEndToEndAndSecurityTest.php` mencakup alur hidup penuh UMKM -> Mahasiswa -> Peer Mentor -> Admin Web, uji IDOR lintas akun, manipulasi pasca-escrow, validasi upload file berbahaya, pencabutan token `force-logout` (HTTP 401), proteksi akun `suspended`, dan isolasi IP `X-Forwarded-For` + throttle HTTP 429. |
| **Composer Dependency Security Audit** | **0 kerentanan (bersih)** | 5 CVE pada `symfony/http-kernel`, `symfony/mailer`, dan `symfony/routing` telah dipatch ke versi aman di `laravel_backend/composer.lock`. |
| **Laravel Production Cache Verification** | **Lulus** | `php artisan config:cache` dan `php artisan route:cache` berhasil tanpa error (siap untuk skrip build Railway), kemudian dibersihkan kembali untuk pengembangan lokal. |
| **Flutter Static Analysis** | **0 issue (`No issues found!`)** | Seluruh berkas Dart di `flutter_frontend` lolos analisis statis tanpa warning maupun error. |
| **Flutter Unit & Widget Tests** | **92/92 lulus** | 88 tes eksisting (Admin Portal 1280x800 & 800x600, durasi kustom mentor, serta zero overflow di seluruh rute pada layar 360x640) + 4 tes baru di `flutter_frontend/test/pre_hosting_network_test.dart` untuk resolusi URL media HTTPS Railway. |
| **Flutter Web Release Build (Vercel)** | **Lulus (`build/web`)** | Kompilasi `flutter build web --release --dart-define=API_BASE_URL=...` selesai bersih (termasuk Wasm dry run). |
| **Android Release APK Build (HP Fisik)** | **Lulus (`app-release.apk`, 59.6 MB)** | Kompilasi `flutter build apk --release --dart-define=API_BASE_URL=...` lengkap dengan AOT Dart, tree-shaking ikon, dan optimasi Gradle/R8 lulus tanpa error. |

---

## 4. Log Temuan Audit Keamanan & Bug yang Sudah Ditambal

Seluruh perbaikan di bawah ini **tidak mengubah fitur normal maupun tampilan UI aplikasi**, melainkan menutup celah keamanan, typo logika backend, dan kendala infrastruktur hosting:

| No | Severity | Area & Berkas | Masalah Sebelumnya | Perbaikan Permanen |
|---|---|---|---|---|
| 1 | **HIGH** | `MsmeProjectController.php` | Endpoint `PUT /api/msme/projects/{project}` memungkinkan perubahan `reward_tc` atau pemaksaan `status` menjadi `completed` setelah proyek berstatus `in_progress` (escrow sudah terkunci). | Memblokir perubahan `reward_tc` dan `status` ketika proyek bukan `open` (HTTP 409/422) serta menetapkan batas `max:1000000`. Edit proyek saat masih `open` tetap berjalan normal. |
| 2 | **HIGH** | `AuthController.php` | Pencarian prefix email saat login (`email LIKE $identifier . '@%'`) tidak meng-escape wildcard SQL `%` dan `_`, sehingga input `%` bisa mencocokkan akun pertama di tabel `users`. | Escape karakter `%`, `_`, `\` dan blokir pencocokan prefix jika input mengandung karakter wildcard. |
| 3 | **HIGH** | `api_client.dart` | Pada `resolveMediaUrl()`, pemanggilan `Uri.replace(..., port: null)` di Dart tetap mempertahankan port lama (`:8000`) saat menulis ulang URL lokal ke domain HTTPS Railway, dan belum menangani host emulator `10.0.2.2`. | Menggunakan `port: baseUri.port` (otomatis menghilangkan port default 443/80), menambahkan dukungan host `10.0.2.2`, serta menambahkan `baseUrlOverride` untuk unit test. |
| 4 | **HIGH** | `bootstrap/app.php`, `config/cors.php`, `.env.example` | Belum ada konfigurasi `trustProxies` untuk reverse proxy Railway (berisiko membuat semua user berbagi 1 kuota rate-limit login dan URL HTTP) dan `allowed_origins` masih hardcoded `['*']`. | Mengaktifkan `$middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'))` dan menjadikan `allowed_origins` dinamis melalui env `CORS_ALLOWED_ORIGINS`. |
| 5 | **HIGH** | `MentorProfileController.php` | Saat hapus akun mentor, pengecekan cash-out menggunakan status `'pending'` (typo), padahal sistem menyimpan status `'pending_transfer'`, serta belum memeriksa `locked_balance > 0`. | Memeriksa `whereIn('status', ['pending', 'pending_transfer'])` dan menolak hapus akun bila masih ada saldo escrow tertahan (HTTP 409), selaras dengan akun Mahasiswa. |
| 6 | **HIGH** | `routes/api.php` | Rute bersama di dalam `auth:sanctum` (`/auth/me`, `/projects`, `/mentoring`) belum dipasang middleware `not_suspended`, dan beberapa endpoint sensitif belum memiliki rate limit. | Menambahkan `not_suspended` sebagai defense-in-depth pada seluruh grup rute terautentikasi (kecuali `/auth/logout`), serta `throttle` pada `confirm-password`, `wallet-adjustment`, `suspension`, dan `updatePin`. |
| 7 | **MEDIUM** | `AdminPortalController.php` & `DisputeController.php` | Ekspor CSV Admin berpotensi terkena CSV Formula Injection (`=`, `+`, `-`, `@`), dan laporan sengketa proyek belum memeriksa apakah pelapor benar-benar terlibat. | Menetralkan sel CSV berawalan karakter formula dengan prefiks `'` serta memvalidasi keterlibatan pelapor pada proyek maupun sesi mentoring (anti-IDOR). |
| 8 | **MEDIUM** | `composer.lock` & `public/storage` | `composer audit` mendeteksi 5 CVE pada paket Symfony, dan symlink `public/storage` belum dibuat secara lokal. | Upgrade `symfony/http-kernel`, `symfony/mailer`, dan `symfony/routing` hingga 0 advisory, serta menjalankan `php artisan storage:link`. |
| 9 | **MEDIUM** | `AndroidManifest.xml`, `web/index.html`, `web/manifest.json` | Label nama aplikasi Android dan PWA Web masih tertulis `"frontend"` dengan warna tema default Flutter. | Diperbarui menjadi `TalentSync` dengan warna tema resmi `#1E3A8A` dan latar `#F8FAFC`. |

---

## 5. Perintah Verifikasi Ulang (Reproducible Commands)

Gunakan perintah berikut kapan saja sebelum merilis pembaruan baru:

### Backend (Laravel)
```powershell
cd c:\laragon\www\talentsync\laravel_backend
php artisan test
composer audit --no-interaction
php artisan config:cache; php artisan route:cache; php artisan route:clear; php artisan config:clear
```

### Frontend (Flutter Mobile & Web)
```powershell
cd c:\laragon\www\talentsync\flutter_frontend
C:\flutter\bin\flutter.bat analyze
C:\flutter\bin\flutter.bat test
```

---

## 6. Checklist Final Saat Eksekusi Hosting (Railway + Vercel + APK)

1. **Konfigurasi Environment Railway (Backend):**
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `APP_URL=https://<domain-railway-kalian>`
   - `TRUSTED_PROXIES=*`
   - `CORS_ALLOWED_ORIGINS=https://<domain-vercel-admin-kalian>`
   - Variabel koneksi MySQL Railway (`DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`).
2. **Penyimpanan Media Persisten di Railway:**
   - Pasang **Railway Volume** pada `/app/storage/app/public` agar file unggahan (foto profil, KTM, CV, bukti tugas, desain voucher) tidak hilang saat redeploy.
   - Jalankan perintah saat deploy/start:
     ```bash
     php artisan migrate --force && php artisan storage:link && php artisan config:cache && php artisan route:cache
     ```
3. **Rotasi Password Admin Default:**
   - Segera ubah kata sandi `admin@talentsync.id` dari nilai demo `password123` setelah database production di-seed.
4. **Build Final dengan Domain Railway Asli:**
   - **Flutter Web Admin (Vercel):**
     ```powershell
     flutter build web --release --dart-define=API_BASE_URL=https://<domain-railway-kalian>/api
     ```
   - **Android Mobile APK:**
     ```powershell
     flutter build apk --release --dart-define=API_BASE_URL=https://<domain-railway-kalian>/api
     ```
5. **Uji Coba Akhir di 1 Perangkat Android Fisik:**
   - Install `build/app/outputs/flutter-apk/app-release.apk` ke HP Android fisik.
   - Uji 1 siklus penuh (Login NIM -> Eksplorasi -> Upload media -> Auto-login setelah force close app -> Koneksi via data seluler/WiFi).
   - Catatan opsional Play Store: `applicationId` di `flutter_frontend/android/app/build.gradle.kts` saat ini masih `com.example.frontend`; aman untuk distribusi APK kuliah/demo, namun ganti (misalnya ke `id.talentsync.app`) sebelum publikasi ke Google Play Store.
