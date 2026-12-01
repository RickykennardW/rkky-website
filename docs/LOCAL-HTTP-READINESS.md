# CampusSpace — perbaikan HTTP 500 lokal dan verifikasi akses

Tanggal: 27 November 2026, Asia/Bangkok. Branch: `development/supabase-https-refactor`.

Status akhir: server lokal berjalan di **http://127.0.0.1:8000** dan halaman publik, Login, Register serta health check telah diverifikasi melalui request HTTP langsung dengan status **200**.

## Akar penyebab HTTP 500

File `.env` utama memang mempunyai APP_KEY yang valid. Masalahnya adalah keberadaan **`.env.local` peninggalan frontend Next.js**, yang hanya mempunyai konfigurasi frontend dan tidak mempunyai APP_KEY.

Urutan yang dibuktikan dari source framework dan proses aktual:

1. Proses console `php artisan serve` mula-mula membaca `.env`, mendapatkan APP_ENV=local dan APP_KEY valid.
2. ServeCommand meneruskan APP_ENV=local ke child server PHP, serta membiarkan environment aplikasi dimuat kembali pada child.
3. LoadEnvironmentVariables melihat APP_ENV=local dan memilih `.env.local` ketika file tersebut ada. File alternate itu menggantikan pemilihan `.env`, bukan lapisan tambahan yang digabungkan dengan `.env` utama.
4. APP_KEY tidak ditemukan pada environment efektif child. Middleware enkripsi cookie/session meminta encrypter dan memicu MissingAppKeyException sebelum controller homepage berjalan.

Reproduksi langsung menghasilkan HTTP 500 pada `/`, `/login` dan `/register`. Probe terpisah dengan APP_ENV=local menunjukkan file efektif `.env.local`, key tidak tersedia dan MissingAppKeyException. Probe console biasa menunjukkan `.env`, key valid dan encrypter berhasil dibuat. Perbedaan parent/child ini menjelaskan mengapa key tampak benar saat diperiksa di .env tetapi request HTTP tetap gagal.

## Pemeriksaan .env, cache, session, middleware dan bootstrap

- `.env` adalah UTF-8 yang dapat dibaca, tanpa BOM UTF-8/UTF-16 dan tanpa byte null.
- Ada tepat satu assignment APP_KEY pada `.env`; key valid untuk AES-256-CBC. Nilai key tidak ditampilkan, diganti atau dibuat ulang.
- Tidak ada APP_KEY/APP_ENV kosong dari environment proses awal yang menimpa konfigurasi.
- Cache konfigurasi tidak aktif ketika masalah diperiksa. Cache bukan akar penyebab.
- Bootstrap aplikasi memakai base path repository yang benar; config/app.php membaca APP_KEY melalui env secara normal. Tidak diperlukan perubahan framework atau hardcoded key.
- Session memakai file, enkripsi tetap aktif, HttpOnly dan SameSite dipertahankan. Cookie secure=false sesuai server HTTP loopback lokal; konfigurasi production tidak diubah.
- AppServiceProvider, middleware web, route protection dan Supabase request guard dipertahankan.

## Pemeriksaan log

Log Laravel terbaru diperiksa melalui ringkasan timestamp/kelas error tanpa menampilkan request context, key, cookie atau kredensial. MissingAppKeyException yang tercatat sesuai reproduksi HTTP sebelum perbaikan. Setelah perbaikan, request halaman publik dan health tidak menambahkan error baru pada log.

Timestamp log menggunakan UTC; error reproduksi sekitar 17:26 UTC pada 26 November adalah sekitar 00:26 Asia/Bangkok pada 27 November.

## Perbaikan yang dilakukan

- `.env.local` lama dipindahkan, dengan seluruh byte isinya tetap dipertahankan, ke:

  `work/local-http-fix/legacy-frontend.env`

  Folder work/ diabaikan Git. Isi file lama tidak dipublikasikan atau dicetak.

- Cache konfigurasi dan compiled views lokal dibersihkan dengan config:clear dan view:clear.
- Seluruh isi `.env` utama tetap identik; pemeriksaan checksum sebelum/sesudah membuktikannya. APP_KEY tidak dirotasi.
- Setelah file legacy tidak lagi menghalangi pemilihan environment, child server Laravel membaca `.env` yang benar dan encrypter berfungsi.
- README diberi catatan diagnosis agar artefak konfigurasi frontend lama tidak dipakai sebagai override Laravel tanpa sengaja.

Tidak ada perubahan source runtime, database, migration SQL, RLS, .env CloudPanel, key production, push atau deployment.

## Verifikasi HTTP langsung

| URL lokal | Hasil |
| --- | --- |
| / | HTTP 200, marker CampusSpace dan Get Started tersedia tanpa login |
| /login | HTTP 200, form login dan CSRF field tersedia |
| /register | HTTP 200, form register dan CSRF field tersedia |
| /health/campusspace | HTTP 200, ready=true, mode=normal |
| CSS Vite | HTTP 200, Content-Type text/css |
| JavaScript Vite | HTTP 200, Content-Type application/javascript |

Sembilan route terlindungi diuji sebagai guest: dashboard, rooms, equipment, bookings, planner, smart-scheduling, monitoring, notifications dan admin. Semuanya menghasilkan **302 menuju Login**.

Cookie session benar-benar tersimpan dan HttpOnly. Token CSRF stabil pada request berurutan menggunakan cookie jar yang sama. Round-trip enkripsi/dekripsi Laravel berhasil. Tidak ada nilai cookie, token CSRF atau ciphertext yang disertakan dalam laporan.

## Verifikasi runtime tanpa pdo_pgsql

Selain tes CLI, request ke runtime HTTP membuktikan bahwa **pdo_pgsql=false dan pgsql=false** pada proses server yang melayani port 8000. Probe sementara yang hanya mengembalikan boolean tersebut telah dihapus sesudah pemeriksaan.

Server verifikasi menggunakan konfigurasi PHP lokal task yang menonaktifkan dua ekstensi PostgreSQL, beserta opsi `--no-reload` supaya konfigurasi PHPRC tetap diteruskan pada child server PHP. Tidak ada perubahan php.ini global atau konfigurasi CloudPanel. Sebelumnya, `php artisan serve` biasa juga sudah diverifikasi menghasilkan HTTP 200 setelah pengarsipan .env.local.

Server saat ini tetap berjalan agar dapat dibuka. Jika .env diubah saat memakai --no-reload, restart server. Untuk development biasa, hentikan server aktif terlebih dahulu, kemudian gunakan:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

## Verifikasi Supabase melalui HTTPS, tanpa perubahan data

Semua pemeriksaan memakai GET dan publishable key pada header apikey, tanpa secret key atau login pengguna:

- Auth settings: **HTTP 200**.
- REST rooms dengan select=id dan limit=1, tanpa user token: **HTTP 401, SQLSTATE 42501, permission denied**, sesuai larangan akses tabel bagi anon.
- Metadata administratif `/rest/v1/`: **HTTP 401, Secret API key required**, sesuai pembatasan endpoint administratif. Tidak digunakan secret key untuk melewati penolakan tersebut.

Hasil ini membuktikan URL, TLS, API key dan konektivitas ke Auth/PostgREST berfungsi; akses guest tetap dibatasi. Tidak ada pembuatan akun, perubahan baris, login yang membuat sesi remote, pemanggilan RPC mutasi atau migration Supabase.

Dokumentasi resmi [Supabase API keys](https://supabase.com/docs/guides/getting-started/api-keys) menjelaskan pemisahan publishable key, user JWT dan endpoint yang memerlukan secret key. Operasi normal aplikasi tetap menggunakan user access token agar RLS berlaku.

## Automated tests

**PASS: 29 tests, 117 assertions**, PHP 8.4.27, dengan pdo_pgsql dan pgsql dinonaktifkan. Tidak ada automated test yang mengakses atau mengubah database Supabase bersama.

Tidak dibuat tes baru yang hanya mengulang perilaku bawaan Laravel; perbaikan ini berupa pengarsipan konfigurasi lokal. Verifikasi integrasi nyata dilakukan melalui HTTP dan pembacaan session/cookie, yang menangkap masalah yang tidak terlihat oleh suite HTTP dengan key testing eksplisit.

## File dan hasil akhir

- Konfigurasi lokal legacy diarsipkan ke work/local-http-fix/legacy-frontend.env, tetap ignored.
- README diperbarui; laporan ini ditambahkan.
- .env utama, source runtime dan seluruh hasil refactor sebelumnya dipertahankan.
- Aplikasi tetap Laravel + Blade + Supabase Auth/REST/RPC, tanpa kebutuhan pdo_pgsql, tanpa Demo Mode, homepage publik dan fitur terlindungi Login/Register.

Server dapat dibuka pada http://127.0.0.1:8000. Tidak ada perubahan database, migration, perubahan .env CloudPanel, push ke main atau deployment.
