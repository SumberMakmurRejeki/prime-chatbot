# PRIME

## About PRIME

**PRIME (Preventive Intelligence Maintenance System)** adalah *Intelligent Maintenance Management System* berbasis web untuk membantu tim merencanakan, melaksanakan, dan memantau maintenance mesin.

PRIME menghubungkan data mesin, jadwal preventive maintenance, hasil pemeriksaan, dan riwayat breakdown dalam satu aplikasi. Dashboard, laporan, dan asisten AI membantu pengguna memahami informasi yang tersedia dan menindaklanjuti pekerjaan maintenance.

## Features

- **Dashboard** — Menampilkan ringkasan mesin aktif dan tidak aktif, status PM, tren pelaksanaan, serta informasi breakdown dalam periode yang dipilih. Tersedia indikator seperti MTBF dan MTBR berdasarkan data yang tercatat.
- **Master Data dan Machine Management** — Mengelola lokasi dan mesin, termasuk status mesin dan akses mesin melalui QR. Data ini menjadi dasar penjadwalan dan pencatatan pekerjaan maintenance.
- **Master PM Checksheet** — Mengelola checksheet, bagian mesin, standar pemeriksaan, dan pilihan tindakan untuk menyusun pekerjaan PM. Admin dapat meninjau dampak perubahan jadwal sebelum menerapkannya.
- **PM Scheduling dan Calendar** — Mengatur jadwal pemeriksaan berdasarkan konfigurasi checksheet dan menampilkan kegiatan maintenance pada kalender.
- **PM Executor** — Membantu Operator membuka pekerjaan PM berdasarkan mesin, mengisi hasil pemeriksaan, menyimpan draft, menambahkan dokumentasi, dan mengirim hasil untuk ditinjau.
- **PM Review dan Approval** — Membantu Admin meninjau hasil PM yang dikirim, melihat dokumentasi dan histori, memperbaiki hasil sesuai akses, serta menyetujui pekerjaan.
- **Breakdown Management** — Mencatat gangguan mesin dan dokumentasi terkait, menutup breakdown, serta menyediakan halaman review bagi Admin.
- **Reports dan Analytics** — Menyediakan laporan PM dan breakdown, termasuk ekspor PDF dan Excel. Dashboard membantu melihat ringkasan dan tren berdasarkan data yang tersedia.
- **AI Assistant** — Menyediakan percakapan bagi Admin untuk bertanya tentang riwayat pengukuran PM dan panduan teknis dari dokumen yang telah diterbitkan. Hasil bergantung pada data, konfigurasi, dan layanan yang tersedia.
- **Knowledge Management** — Memungkinkan Admin dengan izin pengelolaan AI mengunggah PDF berbasis teks, memantau pemrosesan, mencoba ulang dokumen yang gagal, dan memublikasikan dokumen yang siap untuk pencarian.
- **User Management dan Authorization** — Mengelola akun pengguna dan hak akses. Pengelolaan konfigurasi AI dan dokumen pengetahuan memerlukan izin khusus yang terpisah dari peran Admin.

## User Roles

- **Admin** mengelola data master, checksheet, pengaturan, laporan, dan review pekerjaan. Admin dapat menggunakan asisten; pengelolaan AI memerlukan izin khusus.
- **Operator** mengakses mesin, melaksanakan PM, serta mencatat dan menindaklanjuti breakdown sesuai akses yang tersedia.

Akses ditegakkan pada server. Admin tidak menjalankan PM Executor, sedangkan Operator tidak menggunakan menu administrasi atau AI.

## Technology Stack

- **Backend:** PHP 8.5 dan Laravel 13.
- **Frontend:** Vue 3, Inertia, Vuetify, dan Vite; halaman Blade dan Vue digunakan berdampingan.
- **Database:** MySQL untuk aplikasi; SQLite `:memory:` digunakan secara default untuk regression PHPUnit.
- **AI dan knowledge:** integrasi provider AI melalui backend, dengan Qdrant untuk indeks dokumen yang digunakan aplikasi.
- **Pengujian:** PHPUnit, Node.js test runner, dan Playwright.

## System Requirements

- PHP 8.5 dengan ekstensi yang dibutuhkan dependency, termasuk driver PDO MySQL dan SQLite.
- Composer 2, Node.js 24 LTS, dan npm.
- MySQL serta database yang ditujukan khusus untuk instalasi PRIME.
- Flock sebagai local development environment utama. Flock menyajikan direktori `public/` dan memakai `.flockrc` untuk memilih seri PHP dan Node lokal; `.nvmrc` menetapkan versi Node untuk CI.
- Untuk pemrosesan knowledge: `pdftotext`, Qdrant, konfigurasi embedding yang sesuai, dan queue worker jika menggunakan antrean asinkron.

Dependency PHP dan JavaScript mengikuti `composer.lock` dan `package-lock.json`.

## Installation

1. Gunakan source pengembangan resmi di `C:\laragon\www\prime-google` pada branch `main`. Siapkan PHP 8.5, Composer, Node.js 24, dan npm melalui Flock, serta MySQL sesuai persyaratan di atas.

2. Pasang dependency:

   ```bash
   composer install
   npm ci
   ```

3. Jika `.env` belum ada, salin `.env.example` menjadi `.env`. Untuk situs development Flock, gunakan `APP_URL=https://prime-google.test` sesuai nilai pada `.env.example`. Isi `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, serta `DB_PASSWORD` untuk database PRIME yang akan digunakan. Biarkan `DB_URL` kosong jika menggunakan pengaturan `DB_*` tersebut.

   Buat database baru menggunakan alat administrasi MySQL. Periksa kembali nama database dan server sebelum melanjutkan: migration dan bootstrap akan menulis data. Jangan menjalankannya pada database yang berisi data lain atau menimpa `.env` yang sudah digunakan.

4. Untuk `.env` baru yang belum memiliki application key, jalankan:

   ```bash
   php artisan key:generate
   ```

   Jaga `APP_KEY` dan kredensial tetap rahasia. Mengganti key pada instalasi yang sudah menyimpan data terenkripsi dapat membuat data tersebut tidak terbaca.

5. Setelah memastikan koneksi mengarah ke database PRIME yang tepat dan dapat Anda kelola, buat tabel aplikasi:

   ```bash
   php artisan migrate --no-interaction
   ```

6. Buat Admin pertama pada database baru yang tabel `users`-nya benar-benar kosong:

   ```bash
   php artisan prime:admin:bootstrap
   ```

   Masukkan username dan nama, lalu password dan konfirmasinya melalui prompt tersembunyi. Tidak ada password default. Command ini menolak pembuatan jika sudah ada user, termasuk user yang dihapus secara lunak; jangan mengosongkan tabel untuk melewati pemeriksaan tersebut.

7. Bangun aset frontend:

   ```bash
   npm run build
   ```

8. Gunakan situs development Flock `https://prime-google.test` dengan document root `public/`, lalu masuk menggunakan akun yang tersedia. Saat Flock melayani situs, tidak perlu menjalankan `php artisan serve`.

Untuk lingkungan yang sudah tersedia, gunakan `.env`, database, dan akun existing; jangan mengulangi bootstrap atau migration tanpa scope dan persetujuan yang berlaku. Untuk mengerjakan frontend, `npm run dev` dapat digunakan sebagai alternatif build aset.

## Gemini AI Configuration

PRIME menyediakan menu konfigurasi provider untuk Admin yang memiliki izin **Pengelola AI**. API key disimpan terenkripsi dan digunakan melalui backend.

1. Buka [Google AI Studio](https://aistudio.google.com/) dan masuk dengan akun Google. Pada halaman **API Keys**, buat atau pilih project dan buat API key sesuai petunjuk Google. Simpan key dengan aman; jangan memasukkannya ke source code atau repository.
2. Pastikan Admin memiliki izin Pengelola AI. Admin pertama tidak otomatis memiliki izin ini. Jika belum ada pengelola AI, atur `SESSION_DRIVER=database` di `.env`, pastikan pengaturan tersebut efektif dan tabel sesi sudah dimigrasikan, lalu berikan akses awal kepada Admin aktif dengan mengganti `USERNAME_ADMIN` pada command berikut:

   ```bash
   php artisan ai:bootstrap-manager USERNAME_ADMIN
   ```

   Command meminta konfirmasi. Sesi pengguna yang menerima izin akan dicabut sehingga pengguna perlu masuk kembali.
3. Masuk sebagai Admin yang memiliki izin tersebut. Buka **AI Settings → Provider Configuration**, lalu pilih **Tambah Provider**.
4. Isi nama konfigurasi, pilih **Chatbot PRIME** pada **Digunakan untuk**, lalu masukkan:
   - **Base URL:** `https://generativelanguage.googleapis.com/v1beta/openai`
   - **API Key:** key Gemini dari Google AI Studio.
   - **Model:** Model ID Gemini yang tersedia untuk akun dan mendukung chat. Gunakan **Ambil model dari provider** atau masukkan Model ID secara manual.
5. Pilih **Simpan konfigurasi**, lalu **Uji koneksi**. Jika pengujian berhasil dan tombol **Aktifkan** tersedia, aktifkan konfigurasi tersebut.
6. Buka **Assistant**, pilih **Chat Baru**, dan ajukan pertanyaan dengan konteks mesin atau pemeriksaan yang relevan. Jawaban bergantung pada konfigurasi, data, dokumen, dan layanan yang tersedia; periksa kembali hasil sebelum mengambil tindakan.

Untuk menggunakan dokumen sebagai pengetahuan, buka **AI Settings → Knowledge Documents**, unggah PDF SOP/WI/PM berbasis teks, lalu publikasikan setelah pemrosesan selesai. Pemrosesan dokumen memerlukan layanan dan konfigurasi knowledge yang sesuai; konfigurasi chat saja tidak otomatis menyiapkan indeks dokumen.

Google dapat menerapkan kuota atau biaya sesuai project dan layanan yang digunakan. Panduan API key dan endpoint tersedia di [dokumentasi Gemini](https://ai.google.dev/gemini-api/docs/api-key) dan [dokumentasi kompatibilitas OpenAI](https://ai.google.dev/gemini-api/docs/openai).

## Testing

Jalankan pengujian sesuai perubahan dan pastikan konfigurasi test mengarah ke lingkungan yang terisolasi:

```bash
php artisan test --compact
npm run typecheck
node --test tests/JavaScript/*.test.js
```

Perintah JavaScript menggunakan ekspansi wildcard shell, misalnya Git Bash. PHPUnit menggunakan SQLite `:memory:` secara default; pastikan environment, koneksi WebPush, dan storage test terisolasi sebelum menjalankannya. Pengujian khusus MySQL memakai database test terpisah dan mengikuti prosedur pada `C:\laragon\www\prime-management\prime-management\standards\TESTING.md`. Pengujian browser tersedia melalui `npm run test:browser` dan menggunakan konfigurasi Playwright proyek.

