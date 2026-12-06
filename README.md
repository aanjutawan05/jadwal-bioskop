# aanjutawan tiket — Versi Statis v1.2 (siap deploy)

Website pesan tiket bioskop **CGV & Cinema XXI**, versi statis (HTML + CSS + JS + JSON).
Tidak perlu login pelanggan, tidak ada server, tidak ada API key.

- Domain: **https://jadwalbioskop.aanjutawan.pro**
- Folder Hostinger (live): `/home/u877205344/public_html/jadwalbioskop`
  (juga bisa dibuka lewat https://aanjutawan.pro/jadwalbioskop/)
- GitHub: **https://github.com/aanjutawan05/jadwal-bioskop** (repo sudah dibuat, public, branch `main`)

## Isi folder ini

| File | Fungsi |
|---|---|
| `index.html` | Halaman utama (single-page app) |
| `styles.css` | Tampilan navy + biru gaya TIX ID, mobile-first |
| `app.js` | Logika: bioskop, tanggal, jadwal, pilih kursi, diskon CGV, pesanan, e-ticket |
| `data.json` | Data statis: 24 film, 4 bioskop Padang, jadwal 6 Des 2026, nomor WhatsApp admin |
| `admin.php` | **Panel Admin** (khusus admin, login email + sandi) — daftar semua pesanan, ubah status, **tambah film baru** |
| `api/order.php` | API terima pesanan dari situs (POST JSON, simpan ke `data/orders.json`) |
| `api/admin.php` | API admin (daftar pesanan & ubah status, wajib login admin + token CSRF) |
| `api/schedule.php` | **(baru v1.2)** API jadwal otomatis — ambil jadwal terbaru dari jadwalnonton.com, cache server 1 jam |
| `api/custom-films.php` | **(baru v1.2)** API film tambahan admin — baca publik, tambah/hapus hanya admin (login + CSRF) |
| `.htaccess` | **(baru v1.2)** Header cache: `index.html` tidak di-cache, aset JS/CSS/JSON di-cache 1 jam |
| `data/orders.json` | Penyimpanan semua pesanan (dibuat kosong `[]`, terisi otomatis) |
| `data/schedule-cache.json` | **(baru v1.2)** Cache jadwal dari `api/schedule.php` (dibuat otomatis, TTL 1 jam) |
| `data/custom-films.json` | **(baru v1.2)** Film tambahan dari admin (dibuat otomatis saat film pertama ditambah) |
| `data/.htaccess` | Blokir akses web langsung ke folder `data/` (orders.json, config.php, schedule-cache.json & custom-films.json) |
| `data/index.html` | Halaman 403 sederhana untuk folder `data/` |
| `README.md` | File ini |

## Yang sudah termasuk

- **Fokus CGV & Cinema XXI saja**, semua kota di Indonesia (pemilih kota tersedia).
  CGV Padang adalah **CGV Raya Padang** — bukan Transmart Padang (Transmart adalah XXI).
- **Now Showing**: 24 film yang sedang tayang di Indonesia, poster + sinopsis dari TMDB
  (diambil 6 Des 2026). Poster memakai URL publik `image.tmdb.org` — tidak ada API key di file mana pun.
- **Jadwal nyata 6 Desember 2026** dari **jadwalnonton.com** (diambil 6 Des 2026, 09:26 WIB),
  untuk 4 bioskop Padang:
  - CGV Raya Padang — 6 film (3726 MDPL, Hamka Vol. 3, Pulang Kampung, Your Name, Hexed, Baby Shark)
  - Basko City Mall XXI — 5 film, termasuk Hunger Games Premiere 2D 13:30 & 16:25 (Rp150.000)
  - Plaza Andalas XXI — 4 film
  - Transmart Padang XXI — 5 film
- **Tombol "Cek Kursi Asli di TIX ID"** (tombol generik ke https://app.tix.id) di
  daftar jadwal dan di form pemesanan. Penonton mengecek sendiri kursi asli di
  TIX ID — tidak ada lagi panel kursi spesifik per bioskop, tidak ada hitungan
  kursi tersedia di situs ini.
- **Jadwal otomatis saat halaman dibuka (baru v1.2):** setiap kali pelanggan membuka
  situs, `app.js` meminta jadwal hari ini ke `api/schedule.php`, yang mengambil
  jadwal terbaru dari **jadwalnonton.com** untuk 4 bioskop Padang (CGV Raya Padang,
  Basko City Mall XXI, Plaza Andalas XXI, Transmart Padang XXI) dan menyimpannya
  di cache server `data/schedule-cache.json` (TTL 1 jam). Kunjungan dalam 1 jam
  memakai cache tanpa fetch ulang. Kalau jadwalnonton tidak bisa dijangkau, situs
  tetap menampilkan jadwal terakhir (cache lama / snapshot `data.json`) dengan label
  yang jujur. Label di halaman: segar → "Jadwal diperbarui jam HH:MM WIB",
  cache → "Jadwal terakhir yang tersimpan (diperbarui jam HH:MM WIB)".
  `data.json` tetap menjadi cadangan (fallback) dan sumber daftar bioskop + film.
  Catatan: `api/schedule.php` memakai regex murni (tanpa DOMDocument) supaya jalan
  di semua build PHP Hostinger; kalau server memakai proxy keluar, ia membaca
  pengaturan proxy dari environment (tidak ada kredensial di dalam kode).
- **Cache-busting (baru v1.2):** `index.html` memuat `styles.css?v=1.2`,
  `app.js?v=1.2`, dan `app.js` memuat `data.json?v=1.2`. **Naikkan nomor versi
  setiap kali file berubah** supaya browser pengunjung tidak lagi memakai file
  lama dari cache (ini memperbaiki kasus dialog kosong di Chrome lama yang
  memakai `styles.css` lama tanpa aturan `[hidden]`). `styles.css` tetap berisi
  `[hidden]{display:none !important}`.
- **Alur pesan**: pilih tanggal & jam → **tulis kursi yang diinginkan**
  (contoh: `C1, C2`, dipisah koma) dan **kursi cadangan** (contoh: `D1, D2`,
  opsional tapi disarankan) → isi nama & HP → ringkasan → kirim ke WhatsApp
  admin → e-ticket dengan kode booking (contoh: `AJT-XXXXXX`). Jumlah tiket
  dihitung dari kursi yang diinginkan. Pesanan tersimpan di browser
  (localStorage) dan bisa dibatalkan di "Tiket Saya".
  Pesan WhatsApp ke admin berisi: film, bioskop, tanggal & jam, format,
  **"Kursi yang diinginkan: ..."** dan **"Kursi cadangan: ..."**, jumlah kursi,
  total, nama, HP, dan kode booking.
- **Diskon CGV**: 30% untuk setiap 2 tiket (contoh: 2 × Rp54.000 = Rp108.000 − 30% = **Rp75.600**),
  Rp5.000 untuk tiket tunggal; 3 tiket = diskon pasangan + Rp5.000 untuk sisanya (**Rp124.600**).
  Harga XXI tidak berubah.
- **Tombol "Lanjut" mengambang** di atas tepi bawah layar, tinggi 56px, menampilkan total harga.
- Strip tanggal 7 hari (6–12 Des 2026). Tanpa login pelanggan.

## Nomor WhatsApp admin

Sudah terisi di `data.json`, kolom `whatsappAdmin`: **6285159809665**
(dari 085159809665). Tombol WhatsApp di e-ticket membuka `wa.me/6285159809665`
dengan ringkasan pesanan lengkap, termasuk kursi yang diinginkan dan kursi cadangan.

## Panel Admin (di Hostinger, bukan cuma di Muse)

**URL: https://jadwalbioskop.aanjutawan.pro/admin.php**
(tidak ada tautan ke halaman ini di situs pelanggan — hanya admin yang tahu alamatnya).

- **Kunjungan pertama:** halaman menampilkan form "Buat Akun Admin". Buat akun dengan
  **email dan sandi** (sandi minimal 8 karakter). Sandi disimpan HANYA sebagai hash
  di `data/config.php` (file PHP, tidak pernah tersimpan atau tampil sebagai teks).
  Setelah akun dibuat, login berikutnya cukup dengan email dan sandi itu.
  Tidak ada PIN dan tidak ada token/kode setup.
- **Isi panel:** semua pesanan dari SEMUA pelanggan, terbaru dulu — kode booking, nama,
  nomor WhatsApp (tombol "Chat WhatsApp ↗" ke wa.me), film, bioskop, tanggal & jam,
  format, kursi yang diinginkan, kursi cadangan, jumlah kursi, total, waktu pesan,
  dan status. Ada hitungan total / baru / dikonfirmasi / sudah bayar / dibatalkan,
  plus pencarian (nama, HP, film, kode booking) dan filter tanggal & status.
- **Kelola pesanan:** tiap pesanan ada tombol **Dikonfirmasi**, **Sudah Bayar**,
  **Dibatalkan** — status tersimpan di server (`data/orders.json`).
- **Keamanan:** login salah 5 kali berturut-turut mengunci login 1 menit. Lupa sandi?
  Hapus `data/config.php` lewat File Manager, lalu buka lagi `admin.php` untuk
  membuat akun admin baru. Jangan bagikan tautan admin ke pelanggan.
- **Cara kerja:** saat pelanggan menekan "Konfirmasi Pesanan", `app.js` menyimpan
  pesanan di localStorage (seperti biasa) DAN mengirimkannya ke `api/order.php`
  (fire-and-forget, timeout 8 detik). Kalau pengiriman ke server gagal, pesanan
  tetap jalan lewat WhatsApp — kegagalan hanya tercatat di console browser.
  Pesanan yang dibuat SEBELUM panel ini dipasang tidak muncul di panel (hanya
  ada di WhatsApp admin).

## Tambah Film dari panel admin (baru v1.2)

Setelah login di `admin.php`, ada dua tab: **📋 Pesanan** dan **🎬 Tambah Film**.

- **Form Tambah Film:** judul film*, kode film* (unik, contoh: `film-uji-admin`),
  URL poster, sinopsis singkat, genre, durasi (menit)*, plus jam tayang awal
  (opsional): bioskop, tanggal, format, harga, jam tayang (contoh: `13:30, 16:25`).
  *wajib diisi. Hanya bisa diakses setelah login admin, dengan token CSRF yang sama
  seperti endpoint admin lainnya.
- **Langsung tampil di situs live, tanpa upload manual:** film tersimpan di server
  (`data/custom-films.json`, dilindungi `.htaccess` seperti `orders.json`) dan
  `app.js` memuatnya lewat `api/custom-films.php` setiap kali halaman dibuka,
  lalu menggabungkannya dengan film dari `data.json`. Film tampil di rail
  "Sedang Tayang" dan detail film seperti film lainnya, dengan badge
  **"Ditambahkan admin"** dan catatan di detail film. Jam tayangnya tampil di
  jadwal bioskop yang dipilih.
- **Hapus film:** tiap film tambahan di panel ada tombol **✕ Hapus Film** — film
  dan jam tayangnya langsung hilang dari situs. Film dari `data.json` (katalog
  TMDB) tidak bisa dihapus dari panel ini.
- Kalau tidak ada film tambahan, tampilan situs sama persis seperti sebelumnya.

## Deploy ke Hostinger

1. Login ke **hPanel Hostinger** → domain `aanjutawan.pro` → subdomain `jadwalbioskop`
   (sudah dibuat; folder live: `/home/u877205344/public_html/jadwalbioskop`).
2. Buka **File Manager**, masuk ke folder `public_html/jadwalbioskop`.
3. Hapus `default.php` bawaan Hostinger di folder itu (jika masih ada).
4. Upload **semua file** folder ini (`index.html`, `styles.css`, `app.js`, `data.json`,
   `admin.php`, `.htaccess`, folder `api/` dan folder `data/` beserta isinya, `README.md`)
   ke folder tersebut. Jaga nama file tetap sama persis (huruf kecil).
   **PENTING:** setelah upload pertama, jangan timpa `data/orders.json`,
   `data/config.php`, `data/schedule-cache.json`, dan `data/custom-films.json`
   di server saat upload ulang — itu berisi pesanan, akun admin, cache jadwal,
   dan film tambahan admin. Upload ulang hanya `index.html`, `styles.css`,
   `app.js`, `data.json`, `admin.php`, `.htaccess`, dan `api/*.php`.
   **Setelah upload v1.2, flush cache CDN Hostinger** (hPanel → Performa → CDN →
   Flush cache) supaya pengunjung langsung mendapat file baru, bukan file lama
   dari CDN.
5. Buka **https://jadwalbioskop.aanjutawan.pro** — halaman utama harus langsung tampil
   (tidak perlu `index.php` atau database).

## Upload ke GitHub

Repo sudah ada: https://github.com/aanjutawan05/jadwal-bioskop (branch `main`).

```bash
git clone https://github.com/aanjutawan05/jadwal-bioskop.git
cd jadwal-bioskop
cp /path/ke/hostinger-deploy/* .
git add .
git commit -m "aanjutawan tiket v1.2 statis — jadwal otomatis (api/schedule.php) + tambah film admin (api/custom-films.php) + cache-busting"
git push origin main
```

Atau lewat web GitHub: buka repo → **Add file → Upload files** → seret semua file folder ini → **Commit changes**.

## Batasan versi statis (dibanding artifact fullstack)

- **Jadwal diperbarui otomatis saat halaman dibuka** (v1.2, lewat `api/schedule.php`
  + cache server 1 jam). `data.json` kini hanya cadangan: isinya snapshot
  6 Des 2026 untuk 4 bioskop Padang, dipakai kalau jadwalnonton tidak bisa
  dijangkau. Tanggal 7–12 Des di strip tanggal tetap menampilkan jadwal nyata
  dari `api/schedule.php` (bukan "belum diunduh") selama jadwalnonton bisa
  dijangkau; kota lain tetap menampilkan pemberitahuan + tautan ke jadwalnonton.com.
  Empat cron harian (21:00, 06:00, 08:00, 10:00 WIB) tetap memperbarui snapshot
  `data.json` di workspace sebagai cadangan — jangan biarkan cron menimpa
  `app.js` atau mengisi ulang `realSeatChecks` (harus tetap `[]`).
- **Tidak ada peta kursi di situs ini.** Penonton mengetik sendiri kursi yang
  diinginkan dan kursi cadangannya; kursi asli dicek sendiri di TIX ID lewat
  tombol "Cek Kursi Asli di TIX ID". Situs tidak menampilkan hitungan kursi
  tersedia per bioskop dan tidak memblokir kursi yang sudah terisi di TIX ID.
- **Pesanan kini juga tersimpan di server** (`data/orders.json`, lewat `api/order.php`)
  sehingga panel admin di Hostinger bisa menampilkan semua pesanan. Pesanan yang
  dibuat SEBELUM panel admin dipasang tidak ada di sana (hanya di WhatsApp admin).
  "Tiket Saya" di situs pelanggan tetap hanya menampilkan pesanan dari browser itu sendiri.
- Tidak ada pembayaran online — pembayaran mengikuti instruksi admin via WhatsApp.
- Tidak ada API key / kredensial apa pun di file ini — jangan menambahkan kunci TMDB
  atau password ke file yang di-upload.
