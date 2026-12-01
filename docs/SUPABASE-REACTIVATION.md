# CampusSpace — Reactivation setelah rollback tidak sengaja

## Pembaruan kompatibilitas Supabase

Audit READ ONLY terbaru menemukan bahwa kolasi en_US.UTF-8 di production mengubah urutan array fungsi dibanding pengujian kolasi C. Script 004 kini menggunakan COLLATE "C" pada seluruh pengurutan metadata, tanpa mengganti fingerprint atau melemahkan guard. Lihat **SUPABASE-REACTIVATION-DRIFT.md** untuk diagnosis aktual, bukti kompatibilitas production secara baca-saja, hasil regresi dan instruksi terbaru. Laporan berikut mencatat pekerjaan reactivation awal.


Status: SQL reactivation siap untuk review dan eksekusi manual. Branch tetap `development/supabase-https-refactor`. **Tidak ada akses atau eksekusi reactivation pada production dalam pekerjaan ini.**

## Hasil audit migration, verification dan rollback

- `202611260001_https_transition.sql` merupakan pemasangan sekali jalan. Guard yang menolak objek yang sudah ada adalah benar karena rollback mempertahankan tabel, kolom, constraint dan fungsi baru. File 001 tidak diubah; guard tetap aktif.
- `202611260003_rollback.sql` memulihkan definisi asli sync_profile, room_free dan room_schedule dari snapshot; menonaktifkan dua trigger notifikasi; mencabut EXECUTE tiga RPC baru; lalu menandai state rolled_back. File 003 tidak diubah. Rollback tersebut tidak menghapus data atau struktur fasilitas.
- Verification 002 sebelumnya memeriksa status, fasilitas, RLS dan beberapa izin, tetapi belum secara eksplisit memastikan kedua trigger notifikasi aktif dan ketiga definisi fungsi hasil transisi sudah kembali. Verification diperkuat untuk memeriksa semuanya, termasuk larangan grant RPC baru di luar authenticated/owner dan larangan WITH GRANT OPTION.
- Mengubah status menjadi applied saja tidak memulihkan fungsi/trigger/izin. Reactivation menangani semua perubahan tersebut dalam satu transaksi, lalu baru mengubah status.

## File SQL baru

`supabase/review/202611260004_reactivate.sql`

Script hanya menerima state rollback yang lengkap:

1. Tabel state dan inbox transisi sudah ada; state tepat satu baris dengan id=true dan status=rolled_back.
2. applied_at dan rolled_back_at tersedia, dengan urutan waktu yang konsisten.
3. original_functions berbentuk JSON object berisi tepat tiga identitas fungsi yang diharapkan. Definisi fungsi saat ini harus sama dengan snapshot hasil rollback.
4. Kedua trigger notifikasi ada, mengarah ke helper yang benar dan dalam keadaan disabled.
5. Tiga RPC baru ada dan tidak mempunyai grant non-owner dalam kondisi rolled_back.
6. Seluruh metadata schema harus cocok dengan hasil rollback dari backup aktual + SQL Transition terbaru: kolom/default, constraints, indexes, enum values, fungsi/owner/ACL, policies/RLS, trigger, event trigger dan default privileges. Metadata dibandingkan secara kanonik; nomor OID dan data baris tidak digunakan sebagai fingerprint.

Fingerprint ini merupakan guard drift yang sengaja ketat. Penambahan atau perubahan metadata yang belum ditinjau akan menolak reactivation, sedangkan penambahan data pengguna/booking tidak menyebabkan penolakan. Jika mendapat pesan drift, hentikan dan bandingkan objek; jangan menghapus guard atau mengubah konstanta agar script lolos.

Fingerprint referensi berasal dari arsip aktual:

`campusspace-public-campus_private.dump`

SHA-256: `e96f59d349f04c2f9fac8ff101ef841c2df0428e73dffbb90a4b6cbfdb0743e7`.

## Perubahan yang dilakukan reactivation

- Memakai BEGIN/COMMIT, lock timeout 5 detik, statement timeout 30 detik dan advisory transaction lock **832150425**, sama dengan RPC booking dan rollback.
- Mengunci bookings, equipment_loans dan state selama proses agar pergantian trigger/izin tidak bercampur dengan transaksi aplikasi pada tabel tersebut.
- Memasang kembali tiga definisi **persis dari SQL Transition terbaru** dengan CREATE OR REPLACE, tanpa mengganti OID, owner atau ACL fungsi tersebut.
- sync_profile dan room_schedule tetap SECURITY DEFINER dengan search_path kosong. room_free tetap SECURITY INVOKER sebagaimana desain migration; helper ini tidak dijadikan RPC publik.
- sync_profile selalu membuat profil baru sebagai Student, mengabaikan role pada metadata registrasi. Pada UUID yang sudah ada, hanya email disinkronkan; role administratif yang sah tidak ditimpa.
- Mengaktifkan notify_booking_status dan notify_equipment_pickup kembali pada mode normal.
- Mengembalikan EXECUTE tiga RPC baru kepada authenticated: create_booking_with_facilities, list_notifications, mark_notifications_read. Owner tetap mempunyai hak intrinsik; PUBLIC, anon dan service_role tidak mendapat grant RPC baru.
- Memastikan metadata hasil akhir sama dengan hasil SQL Transition terbaru sebelum menandai state applied.
- **Tidak mengubah original_functions, applied_at atau rolled_back_at.** applied_at tetap menunjukkan pemasangan pertama, rolled_back_at tetap menyimpan waktu rollback terakhir. Script ini tidak menambahkan kolom audit baru.
- Mengirim NOTIFY pgrst untuk reload schema cache. NOTIFY berada di dalam transaksi dan baru dikirim PostgreSQL setelah COMMIT berhasil; transaksi gagal tidak mengirim notification. Ini mengikuti [semantik NOTIFY PostgreSQL](https://www.postgresql.org/docs/17/sql-notify.html).

Tidak ada tabel/data yang dihapus atau dibuat ulang, RLS yang dinonaktifkan, import akun, reset password atau penggantian UUID. Script tidak membuat notifikasi retroaktif atas aktivitas yang mungkin terjadi selama trigger dinonaktifkan.

## Pengujian dengan backup aktual

Pengujian memakai PostgreSQL portable **17.12**, endpoint lokal **127.0.0.1:55440**, dan salinan backup aktual yang sudah direstore serta diverifikasi pada pekerjaan sebelumnya. Tidak digunakan schema sintetis sebagai pengganti backup. Database lokal yang sudah ada digunakan kembali; tidak ada CREATE/DROP DATABASE, reset, atau restore overwrite dalam pekerjaan reactivation ini.

Siklus berikut benar-benar dijalankan:

`migration 001 → verification 002 → rollback 003 → reactivation 004 → verification 002`

Kemudian rollback/reactivation diulang setelah terdapat registrasi, booking, approval dan notifikasi pada database pengujian.

### Hasil pengujian SQL

**PASS:** 53 pemeriksaan perilaku SQL dan 29 pemeriksaan tahap/guard/preservasi dalam hasil akhir.

Cakupan meliputi:

- Registrasi dengan metadata Admin tetap menghasilkan Student; hanya tindakan administratif yang sah dapat memberi Admin.
- RLS antar pengguna, anon denial, admin authorization dan akses inbox per pemilik.
- Fasilitas, rollback booking+equipment atomik, approval/rejection, pickup/return, early completion, cancellation dan notifikasi setelah reactivation.
- Dua approval konkuren atas jadwal sama: tepat satu berhasil, yang lain menunggu lock lalu ditolak app_room_conflict.
- Penolakan status selain rolled_back, timestamp hilang, snapshot tidak lengkap, trigger aktif sebagian, grant RPC tidak sesuai, default kolom berubah, policy tambahan dan fungsi hasil rollback yang berubah.
- Kegagalan yang disuntikkan **setelah perubahan fungsi/trigger/grant tetapi sebelum status update**: seluruh perubahan dibatalkan dan snapshot/timestamp tetap sama.
- Eksekusi 004 berulang ketika sudah applied ditolak; migration 001 tetap menolak objek existing.
- Fingerprint seluruh **12 tabel bisnis/Auth** tidak berubah melalui rollback/reactivation, selain tabel state yang memang menjadi sasaran perubahan status/audit rollback. Tabel tersebut mencakup katalog, bookings/items/loans, profiles, Auth users, kedua inbox, private users dan migration ledger.
- Snapshot asli dan OID tiga fungsi tetap sama pada siklus lanjutan.

### Hasil pengujian Laravel tanpa pdo_pgsql

**PASS: 29 tests, 117 assertions**, PHP 8.4.27, dengan ekstensi **pdo_pgsql dan pgsql benar-benar dinonaktifkan** melalui konfigurasi PHP task. SQL diuji melalui alat PostgreSQL portable sehingga tidak memerlukan driver PDO aplikasi.

### Batas pengujian

Tidak ada koneksi atau reactivation production yang dilakukan. Kondisi production rolled_back berasal dari update user. Guard telah diuji pada backup aktual server 17.11 yang dipulihkan pada PostgreSQL 17.12; jika terdapat perubahan metadata live setelah backup/transisi yang tidak sama dengan referensi, script akan menolak dengan aman dan memerlukan audit.

Cache PostgREST production dan alur HTTP nyata belum diuji. Pemeriksaan tersebut dilakukan manual setelah eksekusi yang disetujui. Data fixture hanya ada di database lokal. Semua instance PostgreSQL yang dinyalakan untuk pengujian ini sudah dihentikan; backup asli tetap mempunyai checksum yang sama.

## Instruksi eksekusi manual

1. Pastikan project Supabase yang dipilih benar, jendela pemeliharaan disepakati dan backup yang sesuai tersedia, terutama jika ada data baru sejak backup sebelumnya.
2. Gunakan role administratif pemilik objek yang sama dengan pemasangan awal, yaitu postgres sesuai backup yang diverifikasi. Tidak perlu mengubah owner atau privilege platform agar guard lolos.
3. Baca state sebelum menjalankan script:

```sql
select status, applied_at, rolled_back_at
from campus_private.https_transition_state;
```

Hasil yang diharapkan adalah tepat satu baris rolled_back dengan kedua timestamp tersedia. Tidak perlu menampilkan original_functions ke log.

4. Buka **hanya 202611260004_reactivate.sql**, review, lalu jalankan seluruh file sebagai satu batch di SQL Editor. Pertahankan BEGIN, guard, lock dan COMMIT. Migration 001 dan rollback 003 bukan bagian dari batch ini.
5. Jika terjadi error guard, timeout, permission atau postcondition, hentikan. Pastikan transaksi dibatalkan jika memakai klien dengan transaksi yang masih terbuka; jangan lanjut menjalankan potongan berikutnya atau mengubah state secara manual.
6. Sesudah file 004 sukses, jalankan **202611260002_verification.sql versi terbaru** secara terpisah. Hasil yang diharapkan adalah verification_passed.
7. Baca kembali status; harus applied. applied_at dan rolled_back_at dipertahankan oleh 004. Verifikasi kedua trigger mempunyai tgenabled=O dan tiga RPC baru mempunyai EXECUTE authenticated tanpa grant untuk anon/service_role/PUBLIC.
8. Sesudah verifikasi database diterima, lakukan smoke test aplikasi pada lingkungan yang disetujui: Register Student, Login, katalog, booking, approval, pickup/return dan notifikasi. Tidak ada push atau deployment otomatis yang diperlukan untuk menjalankan SQL ini.

Jika memakai klien SQL command line, aktifkan ON_ERROR_STOP sehingga error tidak diikuti eksekusi statement berikutnya. Kredensial tetap berada pada konfigurasi privat, bukan teks perintah atau log.

## Pengujian ulang di lingkungan terisolasi

Runner repository: `tests/Sql/run_reactivation_cycle.py`. Runner menerima **database hasil restore yang sudah ada dan masih sebelum transisi**, bukan membuat database baru. Ia memeriksa checksum backup, prefix database, data directory di workspace, row counts dan definisi fungsi dari backup sebelum memulai mutasi pengujian.

Contoh dari root repository, ketika server development lokal yang sesuai sudah berjalan:

```powershell
python tests/Sql/run_reactivation_cycle.py --database campusspace_restore_<id> --backup-dir backups/supabase-pre-transition-20261126-214703
```

Ganti <id> dengan nama restore lokal yang benar. Host/port pada runner tetap loopback 55440; script tidak membaca .env dan tidak menerima host production. Database yang sudah ditransisikan akan ditolak tanpa reset. Hasil disimpan ke folder ignored `work/reactivation-cycle/<run-id>/`.

## File yang berubah pada pekerjaan ini

- Baru: supabase/review/202611260004_reactivate.sql.
- Diperkuat: supabase/review/202611260002_verification.sql.
- Baru: tests/Sql/reactivation_structure.sql dan tests/Sql/run_reactivation_cycle.py.
- Baru: laporan ini.
- **Tidak berubah:** migration 001, rollback 003, runtime PHP, .env, Demo Mode yang sudah dihapus, arsitektur HTTP/Auth/RPC, workflow deployment dan backup asli.

## Checklist akhir

- [x] Guard khusus rolled_back dan struktur lengkap, tanpa melemahkan guard migration.
- [x] Fungsi, notifikasi dan RPC authenticated pulih dalam transaksi atomik.
- [x] Snapshot asli, data, OID fungsi, RLS dan role protection dipertahankan.
- [x] Full cycle dari backup aktual dan regresi SQL/Laravel lulus tanpa PDO PostgreSQL.
- [x] Server pengujian dihentikan; tidak ada recreation database atau penghapusan data.
- [ ] Administrator meninjau file dan menjalankan 004 secara manual pada project tujuan.
- [ ] Administrator menjalankan verification terbaru dan smoke test setelahnya.

Tidak ada reactivation production, push atau deployment yang dilakukan oleh agent.
