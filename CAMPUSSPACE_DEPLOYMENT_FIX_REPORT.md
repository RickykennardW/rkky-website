# CampusSpace — Deployment Fix Report

Pemeriksaan 1 Desember 2026, Asia/Bangkok. Status **BLOCKED untuk retry production** sampai penyiapan host, konfigurasi dan SQL disetujui serta diverifikasi.

## Akar penyebab run #23

[Run 46545246580](https://github.com/RickykennardW/rkky-website/actions/runs/46545246580) memvalidasi commit main 00abb1a8544c864049669b7b59a60305a4f91137, hasil merge PR #1. Job Laravel/Vite dan SQL sukses. Job deploy 142294360004 mengunduh artifact Vite yang SHA-nya cocok, kemudian step SSH keluar dengan code 1.

Perintah yang gagal pertama kali adalah baris 12 pada script deployment versi main.

    [[ -L "$current" && -r "$project/.env" && -d "$project/.git" ]]

current berasal dari $HOME/campusspace-releases/current. Audit SSH read-only membuktikan current_guard_exit=1, sedangkan readable .env dan direktori Git exit 0. Release root juga belum ada. SHA-256 script staging yang tertinggal di host sama persis dengan source main, yaitu e496cac99f2dc8ba9dd4435f99c5019bd0267bab647d5ec0da44f125a39aaa8f.

Guard berada sebelum lock, fetch server, direktori release, Composer, readiness, cutover dan pendaftaran trap cleanup. Maka kegagalan terjadi **sebelum cutover**, dan rollback tidak dijalankan. Tidak ada trace per perintah dalam log run lama; kepastian guard berasal dari hash script, urutan source dan evaluasi kondisi host. Staging tetap ada di /tmp/campusspace-deploy.<acak> dan dibiarkan untuk pemeriksaan.

## Git dan lingkup pekerjaan

- Fetch origin menunjukkan main 00abb1a8544c864049669b7b59a60305a4f91137.
- Perbaikan berada di worktree terpisah pada branch codex/deployment-readiness-diagnostics.
- Laporan ini merekam diagnosis awal sebelum publikasi patch. Status publish dan keputusan root aktual ditindaklanjuti dalam CAMPUSSPACE_CLOUDPANEL_READY.md. PR #2 tidak diubah atau digabung.
- Main dan dua worktree pengembangan terdahulu tidak direset atau ditimpa.
- Tidak ada workflow dispatch, rerun deploy, perubahan database asli atau konfigurasi server.

## Kondisi production

| Area | Status | Bukti |
|---|---|---|
| SHA checkout, release marker dan health | PASS release lama | de9bfe4ae7311ef4549b9c1bd560da7182a88d31 |
| Homepage domain biasa | PASS | 200, h1 ada, dua aset CSS/JS yang dirujuk 200 |
| Login | PASS | 200, h1 ada |
| Register / rooms | PASS sesuai release lama | 302 ke Login |
| /dashboard | 404 sesuai route lama | Dashboard lama ada di / |
| Health | PASS release lama | app CampusSpace, ready true, mode demo |
| Atomic release root/current | FAIL | Belum tersedia |
| Maintenance dan public/hot | PASS | Tidak ditemukan |
| Manifest dan public/index.php | PASS | Ada, 0644 |
| Storage dan bootstrap/cache | PASS akun SSH | Shared folders writable; views/cache 0770, sesi/cache/logs 0775 |
| Disk | PASS | Terpakai 11%, sekitar 775 GiB tersedia |
| PHP CLI / Composer | PASS | PHP 8.4.28, Composer 2.10.3 |
| Outbound Supabase dari PHP/cURL host | PASS | Auth settings HTTP 200 |
| APP_KEY | PASS | Ada dan valid menurut Encrypter::supported; nilai tidak ditampilkan atau diubah |
| APP_URL / environment / debug | PASS | HTTPS domain benar, production, debug false |
| Cookie | WARNING | secure true, session file, SESSION_ENCRYPT false |
| PHP-FPM / root efektif baru | NOT TESTED langsung | Respons membuktikan pool lama merender PHP; konfigurasi pool, open_basedir, OPcache dan vhost baru belum dapat diperiksa dari akses yang tersedia |

.env dan config cache lama sama-sama menunjukkan SESSION_ENCRYPT=false. SUPABASE_REALTIME_ENABLED belum ditetapkan. URL Supabase dan publishable key ada dan valid untuk Auth settings. API dari host production melaporkan mailer_autoconfirm=true serta disable_signup=false.

Laravel log terakhir berubah 26 November dan sampel tail memuat error historis. File error nginx/php hari audit berukuran nol. Tidak ada bukti error request baru yang menyebabkan exit shell. Satu probe CLI audit awal gagal karena escaping nama class PHP, lalu dikoreksi menjadi APP_KEY_valid=true. Itu kegagalan probe, bukan exception aplikasi production.

## Blocker setelah guard current

1. Operator harus menyiapkan release root, current, permission dan document root CloudPanel yang sesuai. Membuat symlink saja tidak membuktikan Nginx memakai current/public.
2. SESSION_ENCRYPT harus true untuk release baru. Perubahan format sesi dapat memerlukan login ulang; APP_KEY tetap dipertahankan.
3. Realtime perlu SUPABASE_REALTIME_ENABLED=true sesudah skema serta delivery diuji.
4. Probe nol baris ke rest/v1/campusspace_status_signal dengan key production menghasilkan **404 PGRST205**. Schema belum tersedia di PostgREST. Penanggung jawab Supabase perlu meninjau paket SQL yang sudah tersedia.
5. Auto-confirm email masih aktif. SMTP, callback, allowlist redirect dan pengiriman nyata belum diverifikasi. Readiness menolak konfigurasi auto-confirm.
6. Uji JWT Student/Admin, event dua sesi dan latihan cutover/rollback di staging masih diperlukan dari laporan finalisasi.

Prasyarat tersebut tidak menyebabkan exit pertama run #23 karena belum dicapai. Sesudah symlink tersedia, readiness tetap akan menahan release sampai prasyarat selesai.

## Perbaikan lokal

| File | Perubahan |
|---|---|
| .github/scripts/deploy-campusspace.sh | Guard current/env/repo/writable root terpisah dengan alasan jelas. ERR trap sejak awal memberi phase, line dan exit tanpa command atau env. Fase mencakup previous-health, revision, preparation, Composer, cache, readiness, cutover dan verification. Rollback mencetak tindakan pemulihan dan diagnosis kegagalan pointer. Pesan release terpisah dikoreksi. |
| .github/workflows/deploy.yml | Fase SSH setup, staging, upload dan remote script. Trap metadata aman dan artifact failure hanya untuk baris berawalan [campusspace]. Pipefail dan pembatasan deploy main dipertahankan. |
| app/Services/ProductionReadiness.php | Pemeriksaan schema memanggil probe signal nol baris. Missing schema menambah issue readiness. 401/403 untuk anon dapat diterima sesudah key/URL diperiksa melalui Auth settings. |
| tests/Http/SupabaseTest.php | Regresi missing signal 404 dan penolakan anon yang sesuai. |

Probe schema membuktikan perencanaan endpoint, bukan membership publication atau delivery WebSocket. Semua guard, RLS dan batas transaksi dipertahankan. Artifact tidak mengambil .env, key, log aplikasi mentah atau database dump.

## Pengujian

| Status | Pemeriksaan | Hasil |
|---|---|---|
| PASS | Laravel tanpa pgsql/pdo_pgsql | 37 tests, 147 assertions; HTTP upstream difake |
| PASS | JavaScript | 1 tes lifecycle |
| PASS | Vite | Build berhasil |
| PASS | Composer | Install dan validate --strict berhasil |
| PASS | Script/workflow | bash -n dan actionlint exit 0; shellcheck/pyflakes tidak diintegrasikan pada pemanggilan actionlint |
| PASS | Diagnosis shell argumen salah | Exit nonzero, phase=arguments dan line |
| PASS | Fixture current hilang | Gagal sebelum cutover dengan alasan current symlink missing |
| PASS | PostgreSQL 17.12 terisolasi | Preflight, migration, verification, RLS/RPC behavior, repeat guard, approval concurrency, rollback/reactivation/verification, guard state/schema/trigger, notifikasi, signal dan fingerprint rollback |
| NOT TESTED | Deployment/rollback staging end-to-end | Membutuhkan vhost dan pool yang disiapkan |
| NOT TESTED | CI untuk patch ini | Belum dipush sesuai batas persetujuan |

Cluster SQL loopback 127.0.0.1:55439 memakai database task-generated dan dihentikan setelah tests. Tidak ada kredensial Supabase dipakai dalam suite tersebut.

## Paket SQL dan instruksi anggota tim Supabase

Paket di bawah sudah berada pada main. Salin isi setiap file utuh. Jangan mengeksekusi seluruh folder review sekaligus.

1. Buat logical backup terbaru mencakup data, schema, grants, functions, triggers dan RLS, kemudian uji restore terisolasi. Backup pra-transisi lama tidak mencakup seluruh perubahan/data baru.
2. Setelah izin diberikan, jalankan [preflight](supabase/review/202612010000_signal_preflight.sql) secara utuh. Ia READ ONLY dan rollback; menuntut HTTPS transition applied, nama signal belum dipakai dan publication supabase_realtime dengan UPDATE serta bukan FOR ALL TABLES.
3. Review dan uji [migration signal](supabase/review/202612010001_signal.sql) di development. Script atomik/advisory lock membuat singleton timestamp dengan RLS/SELECT authenticated, enam statement trigger perubahan serta notifikasi submission/return. Hanya timestamp sinyal dipublikasikan, bukan isi booking/inbox. Eksekusi Supabase asli menunggu persetujuan.
4. Verifikasi dengan query di bawah serta subscription UPDATE menggunakan JWT Student yang terotorisasi. Pengujian tulis bersama membutuhkan izin data uji.
5. Siapkan [rollback signal](supabase/review/202612010002_signal_rollback.sql), bukan sebagai langkah rutin setelah migration. Ia melepas publication/grants/trigger/fungsi baru dan mempertahankan singleton/inbox. Karena tabel dipertahankan, preflight instalasi ulang menolak sampai review.
6. Jangan mengulang transition HTTPS, rollback atau reactivation historis untuk memperbaiki deployment ini.

Query verifikasi berikut dijalankan hanya setelah migration yang disetujui berhasil.

    begin read only;
    select status from campus_private.https_transition_state where id is true;
    select relrowsecurity from pg_class
      where oid='public.campusspace_status_signal'::regclass;
    select pubname,schemaname,tablename from pg_publication_tables
      where pubname='supabase_realtime' and tablename='campusspace_status_signal';
    select has_table_privilege('authenticated','public.campusspace_status_signal','SELECT') as user_read,
      has_table_privilege('authenticated','public.campusspace_status_signal','UPDATE') as user_write,
      has_table_privilege('anon','public.campusspace_status_signal','SELECT') as anon_read;
    select polname,polcmd,pg_get_expr(polqual,polrelid) from pg_policy
      where polrelid='public.campusspace_status_signal'::regclass;
    select tgrelid::regclass,tgname,tgenabled from pg_trigger
      where not tgisinternal and tgname in
        ('campusspace_signal_change','notify_booking_submitted','notify_equipment_returned')
      order by 1,2;
    select p.oid::regprocedure,p.prosecdef,p.proconfig,
      has_function_privilege('anon',p.oid,'EXECUTE') as anon_execute
      from pg_proc p where p.pronamespace='campus_private'::regnamespace
      and p.proname in ('signal_campus_status_change','notify_booking_submitted','notify_equipment_returned');
    rollback;

Harapan: applied, RLS true, publication signal ada, user_read=true, user_write=false, anon_read=false, policy SELECT authenticated, enam trigger signal dan dua notifikasi aktif, tiga fungsi SECURITY DEFINER/search_path kosong/anon_execute=false. Query gagal jika tabel belum ada; jangan menambah grant luas untuk menutupi kegagalan.

## Langkah menuju retry aman

1. Setujui patch source dan rencana operator. Push main akan memicu deploy otomatis, sehingga host harus siap sebelum push.
2. Setelah persetujuan konfigurasi, operator mencadangkan .env/vhost lalu menyiapkan root di $HOME/campusspace-releases/current/public, pointer awal ke checkout lama, grup/izin traverse dan SCRIPT_FILENAME berbasis realpath. Ganti $HOME dengan path absolut yang benar di Nginx. Verifikasi open_basedir dan OPcache. Jangan menyalin/menghapus storage lama.
3. Operator mengatur session encryption, flag Realtime, email confirmation dan SMTP yang sah. APP_KEY production dipertahankan. Verifikasi callback tidak membocorkan token_hash ke access logs/APM.
4. Pemilik Supabase melakukan backup, review, uji SQL dan penerapan sesudah izin. Verifikasi schema/publication dan event dua akun. Selesaikan uji login, logout serta transaksi terotorisasi.
5. Latih release atomik dan rollback pada staging. Periksa health SHA lama sebelum switch dan SHA/mode normal/aset setelah switch.
6. Sesudah persetujuan push/production, review diff dan scan rahasia, integrasikan patch melalui mekanisme tim tanpa merge PR #2. Fetch tip main terbaru sebelum finalisasi.
7. Rerun run #23 memakai source lama sehingga tidak mendapat diagnosis patch. Pilih run baru dari SHA yang berisi patch dan telah tervalidasi.
8. Jika health setelah switch gagal, script memulihkan pointer lama dan memeriksa health. Kegagalan pemulihan memerlukan operator. Tidak ada rollback schema/data otomatis.
9. Setelah deploy sukses, periksa mode normal, release SHA, halaman, login Student/Admin, delivery Realtime dan logs. CI hijau saja tidak membuktikan seluruh alur pengguna.

## Kesimpulan

Perbaikan lokal dan bukti siap direview. Website lama tetap sehat. Retry sekarang akan tertahan oleh prasyarat host dan readiness yang belum selesai. Persetujuan terpisah diperlukan untuk konfigurasi CloudPanel/.env, SQL Supabase, push perbaikan ke main dan deployment ulang. Tidak ada perubahan production dari investigasi ini.

## Checksum SQL SHA-256

- 202612010000_signal_preflight.sql — 56a2ef1e7b8fa2d137ec7040eeca3718b1bcc9718673af245415435bf74e080a
- 202612010001_signal.sql — 611e6bb99aa87f42419a58abe61506ca7dc823c74c438e9312f396cbf0cd613e
- 202612010002_signal_rollback.sql — 64aae22e20bda32b08e24b3efeda14123ab27036294e7a533142c6ba026158eb


## Tindak lanjut kesiapan CloudPanel

Root default script kini berada pada /home/rkky/htdocs/.campusspace-releases, bukan HOME akun SSH. Lihat CAMPUSSPACE_CLOUDPANEL_READY.md untuk identitas pool aktual, izin, langkah administrator dan simulasi cutover/rollback yang dijalankan di CI. Pekerjaan lanjutan mendapat persetujuan untuk commit/push patch serta PR terpisah, tetap tanpa merge/deploy.
