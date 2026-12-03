# Deployment CampusSpace — kebijakan Phase 2B

Panduan aktif per 4 Desember 2026. Instruksi historis yang mewajibkan Realtime sebelum cutover digantikan oleh kebijakan ini. Jangan menjalankan ulang migration signal yang sudah di-rollback; objek audit tetap dipertahankan.

## Readiness gate

`php artisan campusspace:check-production --schema` memisahkan hasil berikut:

| Gate | Syarat deployment |
| --- | --- |
| Core | Environment production, debug mati, URL HTTPS production, APP_KEY valid, file session/cache, queue sync, storage writable, aset Vite tersedia, Supabase HTTPS terjangkau. |
| Authentication | Guard Supabase, verifikasi email wajib, session terenkripsi, cookie Secure/HttpOnly, `mailer_autoconfirm=false` dan `disable_signup=false`. Respons settings tidak lengkap tetap ditolak. |
| Optional Realtime | `SUPABASE_REALTIME_ENABLED=false`: SKIP tanpa request ke tabel signal. Schema signal, trigger, publication dan WebSocket tidak memblokir aplikasi inti. |

Jika flag Realtime diaktifkan, gate **selalu menolak aktivasi pada versi ini** sampai verifier keamanan lengkap direview dan diterapkan. Probe schema 200/401/403 saja tidak membuktikan integritas publication/trigger, delivery JWT atau isolasi pengguna. Ini mempertahankan penghentian aktivasi setelah hasil tes anonim Phase 2 yang belum terselesaikan. Tidak ada flag bypass atau sertifikasi keamanan Realtime otomatis pada versi ini.

RLS, otorisasi RPC, middleware email verification, role Student/Admin, dan seluruh job CI tetap berlaku ketika Realtime nonaktif. SQL tests menjalankan migration hanya dalam database terisolasi, bukan production.

## Alur otomatis

Push ke `main` menjalankan `validate` dan `sql`, kemudian `deploy` hanya setelah keduanya berhasil. `workflow_dispatch` pada `main` memakai pemeriksaan yang sama. Workflow memverifikasi tip main dan memakai kode serta artifact dari SHA yang sama.

Deployment mengirim artifact melalui SSH dengan known_hosts terverifikasi, memasang dependency di direktori release baru, serta menautkan `.env` dan storage production yang sudah ada. `.env` lokal tidak disalin. Tidak ada migration database otomatis. Gate dijalankan sebelum pergantian symlink `current` secara atomik.

Sesudah cutover, script memeriksa HTTP health, SHA release, mode normal, homepage, referensi Vite dan checksum aset melalui HTTPS. Kegagalan sesudah switch mengembalikan pointer ke release sebelumnya. Database tidak di-restore oleh rollback aplikasi. Summary dan artifact `deployment-diagnostics-*` berisi alasan gate yang aman, tanpa environment values.

Health adalah pemeriksaan aset dan reachability Auth; HTTP 200 sendiri tidak membuktikan SMTP, otorisasi dengan JWT production, atau Realtime berhasil.

## Konfigurasi host yang sudah tersedia

- Checkout/shared environment: `/home/rkky/htdocs/rkky.my.id`.
- Release root: `/home/rkky/htdocs/.campusspace-releases`.
- Document root CloudPanel: `/home/rkky/htdocs/.campusspace-releases/current/public`.
- PHP 8.4, cURL/OpenSSL, Composer; build Vite dilakukan di CI. Runtime database memakai HTTPS REST/RPC, tanpa kebutuhan `pdo_pgsql`.
- Pertahankan APP_KEY dan kredensial production. Gunakan `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://rkky.my.id`, `SESSION_DRIVER=file`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `CACHE_STORE=file`, `QUEUE_CONNECTION=sync`, dan `SUPABASE_REALTIME_ENABLED=false`.
- `SUPABASE_URL` dan publishable key dipakai bersama JWT pengguna. Service role bukan pengganti otorisasi. Jangan memasukkan backup, dump, token atau `.env` ke Git.
- Secrets workflow yang sudah bekerja: `SSH_HOST`, `SSH_USERNAME`, `SSH_PRIVATE_KEY`, `SSH_KNOWN_HOSTS`; `SSH_PORT` opsional. Tidak perlu mengganti secrets/root/symlink untuk blocker Auth saat ini.

SHA checkout shared boleh berbeda dari release aktif. Periksa `/health/campusspace` dan `current/storage/app/campusspace-release`, bukan hanya `git rev-parse HEAD` di checkout shared.

## Hasil audit dan langkah berikutnya

Evaluasi read-only class gate Phase 2B pada candidate release CloudPanel: **core PASS**, **Realtime SKIP**, **authentication BLOCKED** karena `mailer_autoconfirm=true`. Environment dan file aplikasi host tidak diubah. REST/RPC menolak request anonim sesuai otorisasi; signed JWT Student/Admin belum tersedia untuk tes end-to-end production.

Validasi lokal Phase 2B: PHPUnit tanpa `pdo_pgsql` **47 tests / 199 assertions**; JavaScript **2 tests**; PostgreSQL terisolasi **53 assertions**, termasuk RLS/RPC, concurrency, signal dan rollback/reactivation; build Vite, `composer validate --strict`, dan lint workflow lulus. Regression mencakup Realtime false tanpa probe signal, Auth/email verification tetap wajib, Realtime true tetap ditolak, serta polling tanpa WebSocket. Hasil lokal ini bukan status run GitHub Actions untuk commit baru atau bukti delivery SMTP production.

Release aktif saat audit tetap `de9bfe4ae7311ef4549b9c1bd560da7182a88d31`, mode demo, HTTP 200. Kode baru belum aktif. Ikuti [konfigurasi Authentication/SMTP](authentication-smtp.md) terlebih dahulu; setelah itu push commit terverifikasi ke `main`, atau jalankan **Actions → Deploy CampusSpace → Run workflow → main** jika commit tersebut sudah ada di remote. Jangan rerun SHA lama.

Terima deployment hanya setelah job deploy sukses, record `DEPLOYED release=<SHA>`, health `ready=true`, `mode=normal`, dan `release` sama dengan SHA main target. Push berikutnya memakai alur yang sama otomatis. Uji login dan data nyata setelah cutover; tabel katalog yang kosong bukan alasan mengaktifkan data simulasi.

Catatan backup, migration yang disetujui, dan rollback Phase 2 tersedia dalam [laporan historis database](supabase-production-readiness.md). Investigasi WebSocket ditunda; tidak diperlukan untuk deployment inti.
