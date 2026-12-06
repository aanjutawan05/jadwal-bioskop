# aanjutawan tiket — Versi Statis (siap deploy)

Website pesan tiket bioskop **CGV & Cinema XXI**, versi statis (HTML + CSS + JS + JSON).
Tidak perlu login pelanggan, tidak ada server, tidak ada API key.

- Domain: **https://jadwalbioskop.aanjutawan.pro**
- Folder Hostinger: `/home/u877205344/domains/aanjutawan.pro/public_html/jadwalbioskop`
- GitHub: **https://github.com/aanjutawan05/jadwal-bioskop** (repo sudah dibuat, public, branch `main`)

## Isi folder ini

| File | Fungsi |
|---|---|
| `index.html` | Halaman utama (single-page app) |
| `styles.css` | Tampilan navy + biru gaya TIX ID, mobile-first |
| `app.js` | Logika: bioskop, tanggal, jadwal, pilih kursi, diskon CGV, pesanan, e-ticket |
| `data.json` | Data statis: 24 film, 4 bioskop Padang, jadwal 6 Des 2026, data kursi asli TIX ID |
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
- **Panel "Kursi Asli dari TIX ID"** untuk *The Hunger Games: Sunrise on the Reaping*,
  Basko City Mall Premiere Padang, 6 Des 2026 jam **13:30**: **54 dari 60 tersedia**,
  hanya **B3–B8** terisi, label *"Terakhir dicek 09:04 WIB · Minggu, 6 Desember 2026"*,
  plus tombol **"Cek Kursi Asli"** ke halaman TIX ID.
  Jam **16:25 tidak menampilkan data kursi asli** karena belum pernah dicek.
- **Alur pesan**: pilih tanggal & jam → pilih kursi di peta 6×10 (baris A–F, 10 kursi per baris)
  → isi nama & HP → ringkasan → kirim ke WhatsApp admin → e-ticket dengan kode booking
  (contoh: `AJT-XXXXXX`). Pesanan tersimpan di browser (localStorage) dan bisa dibatalkan di "Tiket Saya".
- **Diskon CGV**: 30% untuk setiap 2 tiket (contoh: 2 × Rp54.000 = Rp108.000 − 30% = **Rp75.600**),
  Rp5.000 untuk tiket tunggal; 3 tiket = diskon pasangan + Rp5.000 untuk sisanya (**Rp124.600**).
  Harga XXI tidak berubah.
- **Tombol "Lanjut" mengambang** di atas tepi bawah layar, tinggi 56px, menampilkan total harga.
- Strip tanggal 7 hari (6–12 Des 2026). Tanpa login pelanggan.

## Sebelum upload — 1 hal yang harus diisi

Isi **nomor WhatsApp admin** di `data.json`, kolom `whatsappAdmin`
(format internasional tanpa `+`, contoh: `6281234567890`).
Selama kosong, tombol WhatsApp menampilkan ringkasan pesanan untuk disalin manual
(tidak ada nomor yang ditebak/diisi sembarangan).

## Deploy ke Hostinger

1. Login ke **hPanel Hostinger** → domain `aanjutawan.pro` → subdomain `jadwalbioskop`
   (sudah dibuat; folder: `/home/u877205344/domains/aanjutawan.pro/public_html/jadwalbioskop`).
2. Buka **File Manager**, masuk ke folder `public_html/jadwalbioskop`.
3. Hapus `default.php` bawaan Hostinger di folder itu (jika masih ada).
4. Upload **semua file** folder ini (`index.html`, `styles.css`, `app.js`, `data.json`, `README.md`)
   ke folder tersebut. Jaga nama file tetap sama persis (huruf kecil).
5. Buka **https://jadwalbioskop.aanjutawan.pro** — halaman utama harus langsung tampil
   (tidak perlu `index.php` atau database).

## Upload ke GitHub

Repo sudah ada: https://github.com/aanjutawan05/jadwal-bioskop (branch `main`).

```bash
git clone https://github.com/aanjutawan05/jadwal-bioskop.git
cd jadwal-bioskop
cp /path/ke/hostinger-deploy/* .
git add .
git commit -m "aanjutawan tiket v1.0 statis — jadwal 6 Des 2026 + kursi asli TIX ID"
git push origin main
```

Atau lewat web GitHub: buka repo → **Add file → Upload files** → seret semua file folder ini → **Commit changes**.

## Batasan versi statis (dibanding artifact fullstack)

- **Jadwal hanya snapshot 6 Des 2026** untuk 4 bioskop Padang. Tanggal lain (7–12 Des)
  dan kota lain menampilkan pemberitahuan + tautan ke jadwalnonton.com, bukan jadwal nyata.
  Untuk memperbarui: ambil jadwal terbaru dari jadwalnonton.com dan ganti isi `data.json`,
  lalu upload ulang.
- **Kursi asli TIX ID hanya untuk Hunger Games 13:30** (data pengecekan 09:04 WIB 6 Des 2026).
  Tidak ada pengecekan otomatis — perbarui `realSeatChecks` di `data.json` setelah cek manual.
- **Pesanan hanya tersimpan di browser pengunjung** (localStorage). Tidak ada database
  bersama, jadi pesanan dari HP lain tidak terlihat di sini, dan kursi yang dipesan lewat web
  hanya ditandai terisi di browser yang sama.
- Tidak ada pembayaran online — pembayaran mengikuti instruksi admin via WhatsApp.
- Tidak ada API key / kredensial apa pun di file ini — jangan menambahkan kunci TMDB
  atau password ke file yang di-upload.
