# Area Store Meyi

Portal garansi dan renewal khusus reseller. Laravel 13, SQLite lokal, Blade dan JavaScript tanpa proses build frontend.

## Menjalankan

Proyek: D:\gawean\store-meyi

Jalankan start-local.ps1 dari PowerShell. Script menjalankan server lokal, antrean notifikasi, serta scheduler penghapusan H+7 secara tersembunyi.

- Web: http://127.0.0.1:8000
- Pratinjau reseller: http://127.0.0.1:8000/preview/reseller
- Pratinjau owner: http://127.0.0.1:8000/preview/owner

Pratinjau hanya aktif pada APP_ENV=local. Data contoh pratinjau tidak ditulis ke database. Database asli dimulai kosong, selain 57 aplikasi, tipe akun, dan pilihan hasil penanganan.

Owner adalah rusellhoney@gmail.com dan wira123widodo@gmail.com. Daftar dan verifikasi email atau masuk melalui Google. Tidak ada password owner bawaan dan tidak ada tombol bypass login.

Konfigurasi SMTP serta Google OAuth terbaru disimpan di .env lokal yang diabaikan Git. Daftarkan callback Google persis sesuai GOOGLE_REDIRECT_URI. Jangan mengganti APP_KEY setelah menyimpan data karena bukti identitas push dan kredensial akun dienkripsi dengan kunci tersebut.

## Setup ulang dari source

1. PHP 8.3+ dengan GD (WebP), SQLite/PDO, mbstring, openssl, fileinfo, curl dan intl.
2. composer install
3. Salin .env.example ke .env dan isi konfigurasi privat.
4. php artisan key:generate
5. Buat file kosong database/database.sqlite.
6. php artisan migrate --seed
7. Siapkan VAPID publik/privat untuk Web Push, lalu jalankan start-local.ps1.

Aset UI dan konverter HEIC sudah berada di public/assets. npm install hanya dibutuhkan jika ingin memperbarui dependency konverter, bukan untuk menampilkan UI.

Untuk hosting: arahkan document root ke public, gunakan HTTPS, set APP_ENV=production dan APP_DEBUG=false, atur URL/callback domain, jalankan queue worker serta scheduler setiap menit. Batas PHP upload minimal 24M dan post 26M; public/.user.ini disediakan. Storage bukti berada di storage/app/private, tidak melalui public/storage.

## Perilaku

- Register → OTP email → nama/WhatsApp → permintaan verifikasi → owner mengecek WhatsApp → akses pengajuan aktif.
- Pemilihan aplikasi membatasi tipe akun. Dropdown selalu bisa dicari.
- Pengajuan menyimpan sisa hari berdasarkan tanggal order + durasi hari. Durasi dipilih dari dropdown dengan pencarian; owner mengatur nama paket dan jumlah harinya melalui Pengaturan data → Durasi. Daftar awal mengikuti ketentuan customer, termasuk 1 bulan = 25 hari, 6 bulan = 130 hari, dan 1 tahun = 300 hari. Total, hari terpakai, dan sisa dihitung pada tanggal laporan. Nilai paket disimpan pada tiket sehingga perubahan pengaturan tidak mengubah riwayat. Hari terpakai dibatasi antara 0 dan total paket, sisa tidak pernah negatif.
- Renewal menyediakan bulan ke, nama tim Canva, profil/PIN Netflix, dan email baru jika diperlukan.
- Editor bukti mendukung crop, sensor permanen, undo, HEIC/HEIF dan format gambar browser. Bukti dikonversi WebP; unduhan owner berupa JPG berlatar putih.
- Batas storage bukti 1.000.000.000 byte (1 GB desimal). Ukuran hasil konversi diperiksa dalam transaksi sebelum tiket disimpan. Saat penuh tersedia tombol WhatsApp Kak Awi.
- Notifikasi aplikasi/email memiliki switch independen. Pengiriman kedua kanal diproses terpisah agar masalah email tidak menahan push.
- Link notifikasi menuju detail tiket yang tepat, termasuk setelah login.
- Status akhir selesai, ditolak, atau dibatalkan memulai retensi 7 hari. Data tiket, kejadian, notifikasi terkait, dan file bukti dihapus oleh portal:purge.
- Service worker tidak menyimpan halaman akun atau bukti ke cache offline.
- PWA menyediakan popup penawaran, tombol pasang dan petunjuk iOS. Dialog instalasi asli dan push bergantung pada browser/perangkat. Push iPhone memerlukan aplikasi dipasang di layar utama.

## Pengujian

php vendor/bin/phpunit

Pengujian menggunakan SQLite memory, fake email, fake antrean dan storage terpisah. Tidak mengirim pesan ke customer.

## Aset ilustrasi

Logo asli: public/assets/logo.jpg, dari gambar pertama customer. Referensi tema lengkap: public/assets/theme-reference.jpg.

Ilustrasi pendamping dibuat dengan built-in Imagegen, lalu disimpan di public/assets/duck-mail.png dan versi produksi public/assets/duck-mail.webp.

Prompt: “A small butter-yellow rubber duck with rosy cheeks beside a pastel turquoise envelope with a pink heart seal and a cream clipboard; softly textured hand-painted sticker art, warm brown outlines, aqua, strawberry pink and butter yellow; tiny musical notes and flower confetti; transparent background, no text, no watermark.”

Motif kecil dan ikon navigasi digambar sebagai SVG dalam proyek. Ikon PWA 192/512 dan maskable berasal dari logo customer.

## Validasi integrasi eksternal

SMTP dikonfigurasi menggunakan akun yang diberikan; keberhasilan OTP/email perlu diuji dengan penerima yang menguasai email tersebut. Login Google perlu penyelesaian login oleh pemilik akun dan callback yang terdaftar di Google Console. Penerimaan push dan pemasangan perlu diuji pada Android/iOS target sebelum produksi.
