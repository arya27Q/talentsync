# 🚀 TalentSync — Mobile Platform Kolaborasi Mahasiswa, UMKM, dan Mentor

![Flutter](https://img.shields.io/badge/Flutter-3.x-02569B?logo=flutter)
![Dart](https://img.shields.io/badge/Dart-3.x-0175C2?logo=dart)
![Laravel](https://img.shields.io/badge/Laravel-11.x-FF2D20?logo=laravel)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-16-4169E1?logo=postgresql)
![Platform](https://img.shields.io/badge/Platform-Android-green)

Aplikasi mobile inovatif yang menghubungkan **Mahasiswa**, **Mitra UMKM**, dan **Mentor** dalam satu ekosistem terpadu berbasis kredit internal **TimeCoin (TC)** dan mata uang **Rupiah**. Dirancang untuk mata kuliah **Pemrograman Aplikasi Bergerak (Kelas 2024A)**, Program Studi S1 Sistem Informasi, Fakultas Teknik, Universitas Negeri Surabaya.

---

## 👥 Tim Pengembang (Kelompok 3)

| Nama Mahasiswa | NIM | Peran Utama |
|---|---|---|
| **Musa Chang Li Panjaitan** | 24051214004 | Frontend Flutter & State Management |
| **Owen Cita Karmanto** | 24051214011 | Backend Laravel RESTful API & Security |
| **Arya Pratama Yudhistira** | 24051214017 | Database Engineer (PostgreSQL) & Logic |
| **Andika Octavianto** | 24051214026 | UI/UX Designer (Figma) & Quality Assurance |

---

## 🌟 Fitur Utama & Ekosistem

1. **Ekosistem Hybrid (TimeCoin & Rupiah):**
   - Transaksi internal menggunakan kredit TimeCoin ($1\text{ TC} \approx \text{Rp}1.000$).
   - Fitur *Cash-Out* TimeCoin ke Rupiah: **0% biaya admin untuk Mahasiswa**, 10% untuk Mentor Freemium (0% jika Mentor berlangganan Premium).
2. **Multi-Role & Single Account:**
   - **Mahasiswa:** Menjelajahi proyek UMKM, mendaftar sesi mentoring, mengunggah portofolio, dan fitur *Switch as a Mentor* (terbuka otomatis setelah menyelesaikan $\ge 5$ proyek UMKM).
   - **Mitra UMKM:** Mempublikasikan proyek dengan alokasi imbalan TimeCoin, menyeleksi mahasiswa ber-badge mentor, memvalidasi hasil kerja, dan memberikan ulasan bintang.
   - **Mentor:** Membuka lapak kelas mentoring dengan tarif TC, mengadakan sesi bimbingan via ruang virtual, dan menyematkan **Badge Rekomendasi Kerja (Endorse)** untuk murid unggulan.
3. **Workspace Kolaborasi & Kanban:**
   - Pelacakan progres tugas interaktif, riwayat *deliverable*, dan chat langsung antar pengembang dan pemberi kerja.

---

## 📚 Indeks Dokumentasi Proyek (`docs/`)

Seluruh rancangan sistem telah didokumentasikan secara komprehensif di dalam folder [`docs/`](file:///c:/laragon/www/talentsync/docs):

* 📄 **[GEMINI.MD](file:///c:/laragon/www/talentsync/GEMINI.MD)** — Pedoman memori AI agen, aturan baku anti-AI slop, SOP teknis, dan *troubleshooting log*.
* 📄 **[docs/analisis_kebutuhan.md](file:///c:/laragon/www/talentsync/docs/analisis_kebutuhan.md)** — Dokumen SRS: Bab I & II (Latar Belakang, FR-01 s/d FR-12, NFR, Batasan Masalah, Model Ekonomi).
* 📄 **[docs/perancangan_sistem.md](file:///c:/laragon/www/talentsync/docs/perancangan_sistem.md)** — Bab III & IV (Arsitektur 3-tier, 5 pilar Flutter, Matriks IPO 1-12, Diagram Use Case & Activity Mermaid, Rencana Pengujian 7 Jenis Testing).
* 📄 **[docs/dokumentasi_ekosistem.md](file:///c:/laragon/www/talentsync/docs/dokumentasi_ekosistem.md)** — Alur bisnis ekosistem hybrid, sirkulasi nilai TimeCoin, dan mekanisme antarperan.
* 📄 **[docs/struktur_menu.md](file:///c:/laragon/www/talentsync/docs/struktur_menu.md)** — Peta sitemap dan panduan UI/UX antarmuka 3 sudut pandang (POV) pengguna.
* 📄 **[docs/struktur_database_table.md](file:///c:/laragon/www/talentsync/docs/struktur_database_table.md)** — Kamus data 14 entitas relasional PostgreSQL lengkap dengan tipe data dan aturan ACID.
* 📄 **[docs/struktur_flutter.md](file:///c:/laragon/www/talentsync/docs/struktur_flutter.md)** — Arsitektur direktori *Feature-First* Flutter dan panduan modul antarmuka.
* 📄 **[docs/struktur_laravel.md](file:///c:/laragon/www/talentsync/docs/struktur_laravel.md)** — Arsitektur RESTful API Laravel, Controller, dan Middleware.
* 📄 **[docs/demo_scenario.md](file:///c:/laragon/www/talentsync/docs/demo_scenario.md)** — Skenario dan panduan demonstrasi presentasi di depan dosen penguji.

---

## 🛠️ Panduan Memulai (Quick Start)

### 1. Menjalankan Frontend Flutter
```bash
# Pindah ke direktori frontend
cd flutter_frontend

# Unduh dependensi
flutter pub get

# Jalankan analisis kualitas kode (Quality Gate)
flutter analyze

# Jalankan aplikasi pada emulator atau perangkat Android fisik
flutter run
```

### 2. Standar Desain UI/UX (Anti AI Slop)
Aplikasi TalentSync menerapkan standar UI/UX profesional ramah manusia:
- **Warna Resmi:** `primaryTan` (`#B88656`), `darkBrown` (`#4D332D`), `warmOffWhite` (`#F9F6F0`).
- **Ikon:** 100% menggunakan bawaan Flutter Material Icons Rounded (`Icons.<name>_rounded`).
- **Tombol Utama:** Berlatar belakang warna coklat solid penuh dengan teks putih tebal.
- **Bebas AI Gimmick:** Tidak ada emoticon stiker berlebihan, badge berkedip palsu, atau gradien neon.

---
-
*© 2026 Tim Pengembang TalentSync — S1 Sistem Informasi Universitas Negeri Surabaya.*
