# Backend SMA Widya Darma

Ini backend REST API (Laravel) buat website resmi & AI Chatbot SMA Widya Darma.

---

## Yang Perlu Terpasang di Laptop

- **PHP minimal versi 8.3** (cek pakai `php -v`).
- **Composer**
- **Python 3 + `Pillow`** *(opsional, otomatis kepakai buat kompres foto ke `.webp` kalau PHP di laptopmu belum ada dukungan WebP di GD).*

---

## Cara Jalanin (Testing Cepat Pakai SQLite)

Tidak perlu nyalain Laragon atau XAMPP dulu. Bawaan `.env.example` sudah langsung diarahkan ke SQLite.

### 1. Clone repo & masuk ke foldernya

```bash
git clone https://github.com/AfnNaufal/be-widya-darma.git
cd be-widya-darma
```

### 2. Install library Laravel-nya

```bash
composer install
```

### 3. Copy `.env.example` jadi `.env` (Gak perlu)

- **Kalau pakai PowerShell / Git Bash / Mac / Linux:**
  ```bash
  cp .env.example .env
  ```
- **Kalau pakai CMD Windows:**
  ```cmd
  copy .env.example .env
  ```

### 4. Bikin file database SQLite kosong

- **Kalau pakai PowerShell:**
  ```powershell
  New-Item -ItemType File -Path database/database.sqlite -Force
  ```
- **Kalau pakai CMD Windows:**
  ```cmd
  type nul > database\database.sqlite
  ```
- **Kalau pakai Git Bash / Mac / Linux:**
  ```bash
  touch database/database.sqlite
  ```

### 5. Generate key Laravel

```bash
php artisan key:generate
```

### 6. Bikin tabel database sekaligus isi data awalnya (migrate + seed)

```bash
php artisan migrate --seed
```

### 7. Jalankan servernya

```bash
php artisan serve
```

Kalau sudah jalan, server ada di `http://localhost:8000`.
Coba buka link ini di browser buat mastiin datanya sudah keluar:
- `http://localhost:8000/api/news`
- `http://localhost:8000/api/teachers`
- `http://localhost:8000/api/profile`

> Catatan soal foto upload: tidak wajib jalanin `php artisan storage:link`, karena di `routes/web.php` sudah ada jalur `/storage/{path}` buat nampilin gambar `.webp` langsung. Kalau mau tetap jalanin `php artisan storage:link` juga silakan.

---

## Command Seeder (Kalau Butuh Isi Ulang Data)

- **Jalanin semua seeder:**
  ```bash
  php artisan db:seed
  ```
- **Reset database dari nol & isi ulang semua data:**
  ```bash
  php artisan migrate:fresh --seed
  ```
- **Jalanin salah satu seeder aja:**
  ```bash
  php artisan db:seed --class=AdminSeeder          # bikin akun admin
  php artisan db:seed --class=KnowledgeBaseSeeder  # isi 5 materi FAQ buat AI Chatbot
  php artisan db:seed --class=SchoolContentSeeder  # isi profil, 6 guru, 3 program, 3 ekskul, SPMB, & 4 berita/galeri
  ```

---

## Akun Login Admin Default

Kalau mau ngetes login admin (`POST http://localhost:8000/api/admin/login` atau di `/admin/login` frontend):
- **Admin Utama:** `admin@widyadarma.sch.id` (atau username `admin`) / password `password123`
- **Admin Test:** `admintest@test.com` (atau username `admintest`) / password `admintest123`

---

## Kalau Mau Pindah ke MySQL (Laragon / XAMPP)

1. Nyalakan MySQL di Laragon/XAMPP, lalu buat database kosong bernama `smaswidyadarma`.
2. Buka file `.env`, lalu ubah bagian `DB_...` jadi begini:
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=smaswidyadarma
   DB_USERNAME=root
   DB_PASSWORD=
   ```
3. Terus jalanin lagi:
   ```bash
   php artisan migrate --seed
   ```

---

## Soal AI Chatbot (Gemini API)

Di `.env`, ada bagian ini:
```env
GEMINI_API_KEY=
GEMINI_MODEL=gemini-3.5-flash-lite
GEMINI_MAX_TOKENS=800
```
- Kalau mau AI-nya jawab pakai LLM Gemini beneran, tinggal isi `GEMINI_API_KEY` pakai key dari Google AI Studio.
- Kalau dibiarkan kosong buat testing, chatbot tetap jalan (sapaan, filter topik sekolah, dan jawaban langsung dari isi `knowledge_base`).

---

## Cara Jalanin Test (PHPUnit)

- **Test upload & kompres WebP (bisa jalan tanpa MySQL):**
  ```bash
  php artisan test tests/Feature/FrontendIntegrationAndWebpTest.php
  ```
- **Jalanin semua test** *(settingan bawaan `phpunit.xml` nembak MySQL database `smaswidyadarma`, jadi pastiin MySQL-nya nyala dulu)*:
  ```bash
  php artisan test
  ```

---

## Kalau Ada Error Waktu Jalanin

- **Muncul error versi PHP di bawah 8.3 (misalnya ketabrak PHP 8.2 dari XAMPP):**
  Pastiin `php -v` di terminal sudah `8.3+`, atau panggil langsung file `php.exe` versi 8.3-nya saat jalanin `composer` / `artisan` (contoh kalau pakai herd-lite di Windows: `"C:\Users\%USERNAME%\.config\herd-lite\bin\php.exe" artisan serve`).
- **Port `8000` bentrok / sudah kepakai:**
  Jalanin di port lain: `php artisan serve --port=8001`.
