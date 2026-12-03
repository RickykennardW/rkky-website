# CampusSpace — Phase 2 production readiness

> Laporan historis Phase 2. Kebijakan deployment aktif ada di [Phase 2B](deployment.md): Realtime nonaktif tidak lagi memblokir aplikasi inti; authentication tetap wajib. Jangan menjalankan ulang migration signal atau melanjutkan investigasi WebSocket untuk cutover inti. Status source belum di-commit di bawah merujuk waktu audit Phase 2, bukan status Git terkini.

Audit 4 Desember 2026, Asia/Bangkok. Source awal: `1925b2d440b3813ea5eea26a321963ec0515fd7e`. **Status terakhir: migration production telah disetujui, diterapkan dan diverifikasi, lalu di-rollback setelah tes WebSocket menghasilkan callback anonim yang tidak diharapkan. Realtime tetap nonaktif.**

## Hasil penerapan yang disetujui dan rollback keselamatan

- Sebelum write, 75 checksum backup diverifikasi ulang; seluruh isi 12 tabel dan metadata existing sama dengan snapshot yang telah diuji. Backup/work/.env tidak tracked Git. Hash migration cocok dengan yang disetujui dan preflight production lulus READ ONLY.
- Migration atomik selesai dengan exit 0. Verifikasi mengonfirmasi satu singleton, tiga helper, delapan trigger, RLS/grants yang dibatasi, dan hanya `public.campusspace_status_signal` di publication. Kontrak HTTPS/RPC existing tetap lulus.
- PostgREST sudah mengenali tabel: probe CloudPanel berubah dari 404/PGRST205 menjadi 401/42501 untuk anon, sesuai SELECT yang ditolak. Ini membuktikan schema cache sudah mengenal tabel, bukan membuktikan seluruh jalur Realtime siap.
- Klien WebSocket hanya menggunakan publishable key yang sama dengan production, tanpa JWT pengguna atau service-role/secret key. Channel melaporkan SUBSCRIBED. Setelah satu update timestamp singleton yang diotorisasi sebagai tes event, callback UPDATE dipanggil sekali dalam jendela 10 detik. Tes negatif berhenti karena mengharapkan nol callback. Isi payload tidak direkam; hasil ini **belum membuktikan baris data bocor**. SDK meneruskan field errors pada callback, sehingga error/control payload perlu dibedakan dari row payload pada investigasi berikutnya.
- Sesuai instruksi pengguna, proses dihentikan dan script rollback yang telah diuji dijalankan, exit 0. Tiga fungsi dan delapan trigger baru dilepas; publication kosong; policy SELECT dihapus; authenticated dan anon tidak memiliki SELECT. Tabel singleton tetap berisi satu baris, dengan RLS aktif, sebagai jejak audit. Tidak ada tabel bisnis yang dipublikasikan.
- Audit sesudah rollback: fingerprint seluruh 12 tabel original sama, fungsi/trigger/policy/constraint/role/grants existing tidak berubah, seluruh 75 checksum backup tetap valid. Tidak diperlukan restore data production.
- Koneksi HTTPS Auth tetap 200; REST rooms, RPC notifications dan tabel signal menolak anon 401. Error PGRST205 tetap hilang karena tabel dipertahankan, tetapi verifikasi Realtime penuh **tidak lulus**: publication/fungsi/trigger sengaja sudah dipensiunkan.
- Gate aplikasi yang masih dilaporkan: Realtime belum enabled dan email confirmation/signup belum sesuai. `SUPABASE_REALTIME_ENABLED=false`, session secure/encryption true, debug false. Jangan menganggap probe schema 401 cukup untuk mengaktifkan flag; probe itu tidak memverifikasi publication/triggers.
- JWT Student tidak tersedia di konfigurasi yang ada, dan tidak ada profil Admin production. Tes SQL READ ONLY sebagai role authenticated/identitas Student bisa membaca profil sendiri dan menjalankan RPC inbox; ini bukan tes signed JWT lewat HTTPS. Tes positif WebSocket dan isolasi lintas pengguna belum selesai.
- Release domain tetap `de9bfe4ae7311ef4549b9c1bd560da7182a88d31`, mode demo, health HTTP 200. Auth/SMTP/UI, environment production dan role pengguna tidak diubah. Source perubahan lokal belum di-commit/push.

Bukti privat penerapan dan rollback berada di `backups/supabase-phase2-20261204-012557/production-apply-20261204-013822/`: `result.json`, `rollback-result.json`, `post-rollback-audit.json`, `anonymous-event-test.json`, dan `probe-identity-classification.json`. Jangan publish folder ini.

Langkah berikutnya adalah diagnosis payload Realtime dan pengujian dengan sesi Student/Admin yang diotorisasi. Jangan menjalankan ulang migration instalasi: preflight memang akan menolak singleton yang sudah dipensiunkan. Aktivasi ulang memerlukan rencana terpisah yang mempertahankan audit/data, tes yang membedakan callback error dari row payload, serta persetujuan sebelum perubahan production berikutnya.

## Kondisi production sebelum penerapan (audit awal)

- PostgreSQL 17.11; transition HTTPS `applied`. Semua 12 tabel aplikasi memiliki RLS aktif. Inventaris merekam 23 fungsi, 7 policy dan 4 trigger aplikasi termasuk trigger profil pada `auth.users`.
- Publication `supabase_realtime` tersedia, bukan `FOR ALL TABLES`, mendukung UPDATE, dan belum memiliki anggota. Tabel `campusspace_status_signal` belum ada. Preflight SQL terbaru lulus langsung di production dalam transaksi READ ONLY.
- Satu akun Auth terkonfirmasi dan satu profil Student. Tabel ruangan, fasilitas, equipment, booking, pinjaman dan inbox kosong. Tidak ada seed/demo yang dimasukkan ke production.
- Kredensial database lokal tersedia untuk administrasi/backup. Koneksi klien memakai TLS (`sslmode=require`, dikonfirmasi oleh `psql`); `pg_stat_ssl` pada backend pooler bukan pengukuran koneksi TLS klien ke pooler. Publishable key tersedia di lokal dan production. Secret key lokal terdeteksi tetapi tidak dipakai untuk otorisasi aplikasi atau probe HTTP.
- Candidate Laravel terbaru pada CloudPanel menghubungi Supabase melalui HTTPS dengan verifikasi sertifikat: Auth settings 200; REST rooms anonim 401/42501; RPC `list_notifications` anonim 401/42501; signal 404/PGRST205. Tidak ada pdo_pgsql dalam jalur REST/RPC aplikasi.
- Uji database-role READ ONLY pada identitas akun existing: satu profil sendiri terlihat, nol rooms/equipment/notifikasi, `is_admin=false`. Ini menguji RLS/RPC pada data asli, bukan membuktikan validasi JWT melalui HTTPS.
- Release yang aktif di domain tetap `de9bfe4ae7311ef4549b9c1bd560da7182a88d31`, mode demo. Kode main sudah menggunakan `App\Services\Supabase\Client`/`ReadQuery`, dengan publishable key dan JWT pengguna. Perubahan ini belum aktif sampai gate deployment terpenuhi. Tidak ada UI atau konfigurasi Auth/SMTP yang diubah.

## Backup dan batas pemulihan

Folder privat, diabaikan Git: `backups/supabase-phase2-20261204-012557/`. ACL folder dibatasi pada pengguna lokal dan SYSTEM. Semua dump menggunakan snapshot READ ONLY yang sama; database source tidak dimodifikasi.

| Artifact | SHA-256 |
|---|---|
| `supabase-full-database.dump` | `e35461ee1d5850b934f847830250365a6fa7244c9a3ef357ef7db901ec34f953` |
| `campusspace-public-campus_private.dump` | `921c22711ce5991f29236a6b0a7e974e60c900fe7be0f522f5c88b73f3805c6f` |

Arsip penuh berhasil dibaca dan didekode seluruhnya. Sebanyak 52 entri data tabel diverifikasi, termasuk Auth dan metadata Storage. Satu parent partisi `realtime.messages` tidak memiliki entri data sendiri; pemeriksaan READ ONLY memastikan jenis partitioned table dan nol baris pada parent. Definisi role disimpan tanpa password. Storage saat audit memiliki nol objek.

Restore terisolasi **mencakup semua data dan metadata aplikasi** pada PostgreSQL 17.12, `127.0.0.1:55441`, memakai password acak lokal. Owners, grants, fungsi, constraints, RLS, policies, default privileges, trigger aplikasi/Auth dan event trigger cocok. Counts dan fingerprint isi seluruh 12 tabel cocok dengan snapshot. Timestamp dinormalisasi ke UTC saat membandingkan fingerprint. Cluster telah dihentikan.

Ini bukan restore seluruh layanan Supabase: Auth helpers dan tabel Auth minimal menjadi prasyarat harness lokal. Arsip penuh tersedia, tetapi restore penuh layanan Supabase belum diuji. Backup database tidak mencakup file Storage, konfigurasi dashboard, SMTP, API keys atau password role. Lihat [cakupan backup Supabase](https://supabase.com/docs/guides/platform/backups).

Bukti privat: `manifest.json`, `SHA256SUMS.txt` (75 file terverifikasi), `restore-verification.json`, `phase2-migration-tests.json`, `final-production-readonly-proof.json`, dan `production-https.json`. Dump dan bukti berisi data/metadata privat dan tidak boleh di-commit atau diunggah ke artifact CI.

## Review dan perubahan yang disiapkan

- `202612010000_signal_preflight.sql`: tetap READ ONLY, kini memiliki batas waktu 15 detik.
- `202612010001_signal.sql`: transaksi atomik/advisory lock dipertahankan; lock timeout 5 detik dan statement timeout 60 detik membatasi dampak lock saat production sibuk.
- Migration membuat satu tabel singleton berisi boolean dan timestamp, tiga fungsi trigger dan delapan trigger: enam pengubah signal, satu receipt pengajuan booking dan satu receipt pengembalian equipment. Hanya signal timestamp yang ditambahkan ke publication. Perubahan ini juga menambah dua jenis receipt pada inbox untuk transaksi mendatang; bukan hanya perubahan transport Realtime.
- RLS diaktifkan sebelum COMMIT. Default grants Supabase yang luas dicabut secara eksplisit. Pengguna authenticated memperoleh SELECT saja; anon tidak mendapat akses. Fungsi SECURITY DEFINER memakai search_path kosong dan EXECUTE dicabut dari semua role non-owner. Tidak ada penghapusan/update baris bisnis existing dalam migration.
- Migration bukan idempotent no-op. Instalasi kedua sengaja gagal tanpa mengubah singleton/data. Rollback mempertahankan singleton dan inbox, sehingga pemasangan ulang sesudah rollback memerlukan review terpisah.
- Risiko operasional: semua perubahan sumber memperbarui singleton yang sama sehingga transaksi dapat menunggu lock signal. Statement trigger juga berjalan pada statement yang memengaruhi nol baris. Pengiriman WebSocket masih harus diuji pada layanan Supabase, bukan disimpulkan dari tes SQL.
- `202612010003_signal_verification.sql` adalah pemeriksaan READ ONLY baru: bentuk tabel/PK/singleton, RLS, privileges/policy, publication, delapan trigger dan keamanan tiga helper. Tidak mengubah PostgREST cache atau mengaktifkan flag aplikasi.

SHA-256 migration yang diuji dan siap dimintakan persetujuan:

`288e91e430cb7ab050fae6cd2798d4eddc122a30722abfe691c8fc4a6ef8b2e1`

## Hasil testing

- Restore: sembilan kategori metadata cocok, seluruh count/fingerprint baris aplikasi sama dengan source.
- Clone data asli: migration sukses tanpa mengubah 12 tabel existing; dua pengguna fixture lokal memverifikasi isolasi booking/inbox; authenticated hanya membaca singleton; anon dan penulisan signal ditolak; enam trigger signal diuji.
- Saat tabel sengaja dikunci di clone, migration timeout dan rollback seluruh instalasi parsial. Tidak ada singleton atau perubahan baris yang tertinggal.
- Repeat install ditolak; rollback mempertahankan data/singleton; preflight menolak pemasangan ulang pada signal yang sudah dipensiunkan.
- Suite SQL terisolasi lulus: RLS/RPC, concurrency approval, transition/rollback/reactivation, signal verification, repeat install dan trigger behavior. Tidak memakai Supabase production.
- Laravel tanpa pdo_pgsql: 37 tests / 147 assertions lulus. JavaScript lifecycle: satu tes lulus.
- Pemeriksaan READ ONLY terakhir: seluruh 12 tabel production identik dengan backup, signal tetap belum ada, publication tetap kosong. Tidak ada perubahan schema/data production dari pekerjaan ini.
- Tes signed-user REST/RPC lewat CloudPanel dan event WebSocket dua identitas belum dilakukan. Tidak ada kredensial login/JWT pengguna yang digunakan. Satu akun production terkonfirmasi belum cukup untuk uji lintas dua pengguna. Detail [otorisasi Postgres Changes](https://supabase.com/docs/guides/realtime/postgres-changes).

## Rencana penerapan awal (historis, sudah dijalankan lalu di-rollback)

Pengguna telah menyetujui **penerapan hanya migration signal di atas ke database production**. Pemeriksaan drift/backup/preflight, penerapan file dengan hash yang sama, verifikasi READ ONLY, dan schema cache sudah dijalankan. Migration mengirim `NOTIFY pgrst, 'reload schema'` setelah COMMIT. Hasil serta rollback keselamatan dijelaskan pada bagian paling atas; rencana ini tidak menjadi izin untuk menerapkan ulang signal yang telah dipensiunkan.

Penerapan schema belum mengizinkan aktivasi fitur. `SUPABASE_REALTIME_ENABLED` tetap false sampai tes REST/RPC dengan JWT sah, subscription/delivery UPDATE, penolakan anonim, dan isolasi pengguna selesai. Pengujian ini memerlukan sesi akun yang diotorisasi serta persetujuan bila perlu membuat akun/data uji production. Tidak memakai service role sebagai pengganti pengguna.

SMTP, Login/Register, email verification, konfigurasi role dan pengisian katalog asli tetap pekerjaan berikutnya. Gate email masih akan menahan deployment sesudah schema siap; tidak dihapus dalam Phase 2.
