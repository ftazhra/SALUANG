# Panduan Deploy SALUANG ke InfinityFree melalui FileZilla

Panduan ini hanya menyiapkan file lokal. Tidak ada proses unggah otomatis dan tidak mengubah database hosting.

## Susunan hosting

- Document root domain: `/htdocs`
- Aplikasi Laravel: `/htdocs/saluang_app`
- Media publik: `/htdocs/storage`
- Root Laravel `/htdocs/saluang_app/storage` tetap untuk cache, session, log, dan file internal.
- `public/storage` lokal adalah junction ke storage lokal. Jangan unggah folder/link itu dan jangan membuat `public/public`.

## Konfigurasi media

Di `.env` lokal, `MATERIAL_STORAGE_PATH` harus menunjuk folder media lokal, misalnya:

```dotenv
MATERIAL_STORAGE_PATH=C:/xampp/htdocs/SALUANG_KEL7/storage/app/public
```

Di `.env` hosting yang sudah ada, pastikan nilainya menunjuk folder media hosting:

```dotenv
MATERIAL_STORAGE_PATH=/home/vol19_1/infinityfree.com/if0_43460206/htdocs/storage
```

Edit hanya baris tersebut pada `.env` remote bila memang belum sesuai. Jangan unggah `.env`, jangan mengganti `APP_KEY`/konfigurasi database hosting, dan jangan menghapus atau menimpa isi `/htdocs/storage`.

## FileZilla: file lokal ke tujuan remote

Sebelum unggah, cadangkan file remote yang akan diganti. Unggah hanya perubahan aplikasi yang sudah ditinjau.

Jangan unggah `config\MaterialController.php` lokal: file itu berada di folder konfigurasi dan mendeklarasikan class controller duplikat sehingga dapat menghentikan bootstrap Laravel. File tersebut tidak termasuk source konfigurasi aplikasi.

| Sumber lokal | Tujuan remote |
|---|---|
| Isi `C:\xampp\htdocs\SALUANG_KEL7\app\` | `/htdocs/saluang_app/app/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\bootstrap\` | `/htdocs/saluang_app/bootstrap/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\config\` | `/htdocs/saluang_app/config/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\routes\` | `/htdocs/saluang_app/routes/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\resources\` | `/htdocs/saluang_app/resources/` |
| `C:\xampp\htdocs\SALUANG_KEL7\app\Http\Controllers\Guru\MaterialController.php` | `/htdocs/saluang_app/app/Http/Controllers/Guru/MaterialController.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\database\migrations\2026_11_24_000001_add_created_by_to_subchapters_table.php` | `/htdocs/saluang_app/database/migrations/` |
| `C:\xampp\htdocs\SALUANG_KEL7\database\migrations\2026_11_24_000002_create_school_evaluation_settings_table.php` | `/htdocs/saluang_app/database/migrations/` |
| `C:\xampp\htdocs\SALUANG_KEL7\composer.json` dan `composer.lock` | `/htdocs/saluang_app/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\vendor\` jika dependensi tidak dipasang di hosting | `/htdocs/saluang_app/vendor/` |
| `C:\xampp\htdocs\SALUANG_KEL7\deployment\infinityfree\index.php` | `/htdocs/index.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\deployment\infinityfree\root.htaccess` | `/htdocs/.htaccess` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\public\build\` | `/htdocs/build/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\public\css\` | `/htdocs/css/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\public\images\` | `/htdocs/images/` |
| Isi `C:\xampp\htdocs\SALUANG_KEL7\public\js\` | `/htdocs/js/` |
| `C:\xampp\htdocs\SALUANG_KEL7\public\favicon.ico` dan `robots.txt` | `/htdocs/` |
| `C:\xampp\htdocs\SALUANG_KEL7\deployment\infinityfree\saluang_app.htaccess` | `/htdocs/saluang_app/.htaccess` |

## Verifikasi versi PHP tanpa SSH

Untuk pemeriksaan deployment sementara, unggah tiga file pemetaan root/controller secara spesifik yang tercantum pada tabel FileZilla di atas.

File root tersebut menjaga file/folder aset di `/htdocs` tetap dilayani langsung, meneruskan route Laravel yang tidak memiliki file ke `/htdocs/index.php`, dan menolak akses HTTP langsung ke `/saluang_app`. Jangan unggah `public\.htaccess` ke `/htdocs` untuk susunan ini; file tersebut ditujukan untuk document root Laravel standar.

Setelah login sebagai Guru ID 26, buka `/guru/chapters` melalui situs yang sama dan periksa respons Network/DevTools:

- `X-SALUANG-ENTRY-BUILD: saluang-entry-20261124-b` membuktikan front controller di `/htdocs/index.php` menjalankan versi pemeriksaan ini.
- `X-SALUANG-CHAPTERS-BUILD: saluang-guru-chapters-20261124-a` dan JSON `build_marker` membuktikan `MaterialController@index` tersebut yang menjawab.
- Setelah kedua marker terlihat, tambahkan `?chapter_diagnostics=1` untuk membaca diagnostik terbatas. Jangan bagikan respons materi lengkap; bagikan hanya `build_marker` dan `chapter_diagnostics`.

Sebelum mengganti `.htaccess` remote, unduh salinannya sebagai cadangan dan periksa aturan yang ada. Pertahankan aturan domain/hosting lain yang masih diperlukan; gabungkan aturan `deployment\infinityfree\root.htaccess` dan hapus/ubah hanya aturan Laravel lama yang mengarahkan request ke `/saluang_app/public/index.php`. Jangan menimpa file remote tanpa membandingkan isinya.

Jika marker entry tidak ada, periksa Document Root domain di panel InfinityFree dan pastikan `deployment\infinityfree\index.php` diunggah sebagai `/htdocs/index.php`—jangan unggah `public\index.php` ke lokasi itu. Jika marker entry ada tetapi marker chapters tidak ada, periksa target upload controller `/htdocs/saluang_app/app/Http/Controllers/Guru/MaterialController.php`, route cache remote, dan OPcache.

Tanpa SSH, hapus hanya file route cache Laravel yang benar-benar ada di `/htdocs/saluang_app/bootstrap/cache/` (misalnya `routes-v7.php`), jangan menghapus `packages.php` atau `services.php`. Jika kedua file sudah benar tetapi marker lama tetap muncul, OPcache mungkin belum menginvalidasi PHP; gunakan opsi restart PHP di panel bila tersedia atau hubungi dukungan InfinityFree. Jangan membuat endpoint reset cache publik. Hapus header fingerprint sementara dari wrapper serta marker dan diagnostik dari controller setelah verifikasi selesai.

Saat mengunggah folder aplikasi, jangan mengganti `.env`, database/file database, isi `/htdocs/saluang_app/storage`, atau isi `/htdocs/storage`. Jangan mengunggah `.git`, `node_modules`, `public/storage`, maupun folder `deployment` selain file yang dipetakan secara eksplisit di atas. Jangan unggah keseluruhan folder `public` sebagai satu folder ke `/htdocs`.

## Migrasi materi bersama dan penetapan Evaluasi Akhir

Fitur kontribusi subbab bersama memerlukan migrasi `2026_11_24_000001_add_created_by_to_subchapters_table.php`. Migrasi menambah FK nullable `subchapters.created_by` dan mengisi subbab lama menggunakan pemilik Bab (`chapters.user_id`). Migrasi tidak mengubah Bab, media, blok materi, kuis, evaluasi, atau nilai. Rollback akan ditolak jika sudah ada kontribusi yang dibuat Guru selain pemilik Bab.

Penetapan bank Evaluasi Akhir per sekolah memerlukan migrasi `2026_11_24_000002_create_school_evaluation_settings_table.php`. Migrasi hanya menambah tabel pengaturan sekolah dengan referensi Guru aktif dan pencatat penetapan; tidak mengubah soal atau riwayat/hasil evaluasi.

Audit lokal hanya menguji migrasi pada SQLite in-memory; kedua migrasi belum dijalankan pada database lokal maupun hosting. Sebelum produksi, buat dan uji cadangan yang dapat dipulihkan, uji migrasi pada salinan/staging, dan minta persetujuan perubahan database. Jangan unggah kode yang bergantung pada kolom/tabel baru sebelum skema hosting berhasil dimigrasikan.

Untuk mengaktifkan pemilihan oleh Guru penanggung jawab, atur `SALUANG_EVALUATION_MANAGER_TEACHER_ID` pada `.env` remote ke ID akun Guru yang memang ditunjuk. Jangan mengunggah `.env` atau membagikan nilainya. `SALUANG_DEFAULT_EVALUATION_TEACHER_ID` tetap didukung sebagai konfigurasi lama; penetapan sekolah yang tersimpan akan diprioritaskan.

## Pembaruan CRUD kolaborasi materi (tanpa migrasi baru)

Perubahan ini memberi Guru IPA satu sekolah hak CRUD bersama pada Bab, Subbab, dan media tanpa menambah atau menjalankan migrasi. `chapters.user_id` dan `subchapters.created_by` tetap mencatat pembuat asli. Semua route CRUD Guru kini memakai class `CollaborativeMaterialController` yang berbeda dari handler lama; route detail dan seluruh operasi Bab/Subbab perlu ikut diperbarui agar tidak bergantung pada class lama yang mungkin masih termuat di runtime hosting. Sebelum unggah, pastikan fitur `created_by` yang sudah ada sebelumnya memang tersedia pada hosting; jangan menjalankan migrasi hanya sebagai bagian dari pembaruan ini.

| KIRI — komputer Windows | KANAN — hosting FileZilla |
|---|---|
| `C:\xampp\htdocs\SALUANG_KEL7\app\Http\Controllers\Guru\CollaborativeMaterialController.php` | `/htdocs/saluang_app/app/Http/Controllers/Guru/CollaborativeMaterialController.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\app\Http\Controllers\Guru\MaterialController.php` | `/htdocs/saluang_app/app/Http/Controllers/Guru/MaterialController.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\app\Services\TeacherMaterialFeedService.php` | `/htdocs/saluang_app/app/Services/TeacherMaterialFeedService.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\routes\web.php` | `/htdocs/saluang_app/routes/web.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\public\js\guru-materi.js` | `/htdocs/saluang_app/public/js/guru-materi.js` |
| `C:\xampp\htdocs\SALUANG_KEL7\public\css\guru-materi.css` | `/htdocs/saluang_app/public/css/guru-materi.css` |
| `C:\xampp\htdocs\SALUANG_KEL7\resources\views\guru\partials\materi.blade.php` | `/htdocs/saluang_app/resources/views/guru/partials/materi.blade.php` |
| `C:\xampp\htdocs\SALUANG_KEL7\resources\views\guru\dashboard.blade.php` | `/htdocs/saluang_app/resources/views/guru/dashboard.blade.php` |

Unggah dengan mode Binary. Urutan aman: `CollaborativeMaterialController.php`, `MaterialController.php` (kompatibilitas), dan service terlebih dahulu; unggah `routes\web.php` setelah class baru tersedia; lalu JavaScript dan CSS; kemudian partial materi dan dashboard sebagai referensi versi aset terakhir. Jangan unggah tes otomatis. Pembaruan ini tidak memerlukan migrasi, `.htaccess`, `.env`, storage, atau perubahan data produksi.

Konfirmasi penghapusan memperingatkan bahwa relasi database menghapus Subbab, media/blok, soal kuis, progres/jawaban/percobaan yang bergantung pada materi; riwayat nilai tetap ada tetapi relasi Bab/Subbabnya dilepas. File media yang masih direferensikan materi lain tidak dihapus. Karena penghapusan bersifat permanen, uji CRUD destruktif terlebih dahulu di staging atau hanya pada materi draft khusus yang memang disiapkan untuk pengujian.

Setelah unggah, lakukan hard refresh. Di DevTools → Network, pastikan `guru-materi.js?v=22` dan `guru-materi.css?v=30` dimuat, lalu periksa `GET /guru/chapters` dan detail Bab. Jika API gagal, notifikasi sekarang menampilkan metode, path, status HTTP, Content-Type, dan tujuan redirect jika terlihat oleh browser. Respons produksi InfinityFree tetap harus diperiksa langsung; hasil tes lokal bukan bukti hosting sudah berhasil.

## Membuat kode undangan Guru

Admin membuat kode baru dari root Laravel pada lingkungan yang terhubung ke database tujuan:

```powershell
php artisan saluang:invite-teacher "SMP Negeri 21 Banjarmasin" --days=7
```

Argumen nama sekolah wajib diisi; masa berlaku dapat diatur 1–90 hari. Perintah mencetak kode acak satu kali pakai dan database hanya menyimpan hash-nya. Berikan kode tersebut secara privat kepada Guru. Kode lama/sekolah bukan pengganti kode undangan. Jangan menjalankan perintah dengan konfigurasi database lokal yang menunjuk database produksi tanpa sengaja.

## Urutan unggah

1. Pastikan cadangan remote tersedia dan konfirmasi `.env`, database, `/htdocs/saluang_app/storage`, serta `/htdocs/storage` tidak dipilih untuk overwrite.
2. Setelah persetujuan perubahan database dan verifikasi staging, unggah hanya berkas migrasi yang belum tercatat ke `/htdocs/saluang_app/database/migrations/`.
3. Dari root `/htdocs/saluang_app`, periksa `php artisan migrate:status`. `php artisan migrate --force` akan menjalankan **semua** migrasi pending, bukan hanya dua berkas di atas; hentikan proses jika ada migrasi pending yang belum ditinjau dan disetujui.
4. Jalankan `php artisan migrate --force` hanya setelah cadangan terverifikasi, staging berhasil, daftar pending ditinjau, dan persetujuan diberikan. Jika hosting tidak menyediakan shell Artisan, jangan membuat endpoint web untuk menjalankan migrasi; minta metode resmi dari penyedia/administrator database.
5. Setelah migrasi berhasil, atur ID Guru penanggung jawab di `.env` remote tanpa mengunggah/menampilkan file tersebut, lalu unggah kode aplikasi ke `/htdocs/saluang_app`, kecuali item yang dikecualikan di atas.
6. Unggah aset statis ke `/htdocs` sesuai tabel; `public/storage` tetap dikecualikan.
7. Unggah `deployment\infinityfree\index.php` ke `/htdocs/index.php`, lalu `.htaccess` aplikasi ke `/htdocs/saluang_app/.htaccess`.
8. Periksa `MATERIAL_STORAGE_PATH` pada `.env` remote tanpa mengganti nilai rahasia atau koneksi database.
9. Buka situs, uji login dan satu media baru, lalu periksa gambar/video pada URL `/storage/<path-relatif>`. Langkah ini belum dilakukan terhadap hosting oleh audit lokal ini.

Jika cache konfigurasi Laravel aktif, jalankan `php artisan config:clear` dari root `/htdocs/saluang_app` setelah mengubah `SALUANG_EVALUATION_MANAGER_TEACHER_ID` atau konfigurasi `config/database.php`, bila hosting menyediakan shell Artisan. Perintah ini hanya membersihkan cache konfigurasi.

Simpan dahulu `index.php` dan `.htaccess` remote sebelumnya agar dapat dipulihkan bila pemeriksaan pasca-unggah gagal.
